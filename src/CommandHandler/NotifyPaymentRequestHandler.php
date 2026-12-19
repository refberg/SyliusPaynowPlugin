<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\CommandHandler;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Command\NotifyPaymentRequest;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPaynowPlugin\Notification\Notification;
use Refberg\SyliusPaynowPlugin\Notification\NotificationParserInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;

/**
 * Handles a Paynow notification stored by Sylius' notify endpoint.
 *
 * The signature is verified against the stored raw body, then the status is read from the Paynow API,
 * so the status in the notification body is never trusted and a stale or replayed notification cannot
 * move the payment backwards.
 *
 * Transient API failures and rejected plugin credentials (HTTP 401/403) are rethrown:
 * with a sync:// payment request transport the endpoint then answers 5xx and Paynow retries.
 *
 * @internal
 */
final readonly class NotifyPaymentRequestHandler
{
    use PaymentRequestHandlerTrait;

    /**
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     */
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private CredentialsResolverInterface $credentialsResolver,
        private NotificationParserInterface $notificationParser,
        private PaymentSynchronizerInterface $synchronizer,
        private PaymentLockerInterface $paymentLocker,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
        private ?PaymentRequestRepositoryInterface $paymentRequestRepository = null,
    ) {
    }

    public function __invoke(NotifyPaymentRequest $command): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($command);
        $payment = self::corePayment($paymentRequest);

        try {
            $method = $paymentRequest->getMethod();
            $credentials = $this->credentialsResolver->resolve($method);
        } catch (InvalidConfigurationException $exception) {
            $this->failRequest($paymentRequest, $exception->getMessage());

            return;
        }

        $notification = $this->notificationParser->parseStoredPayload($paymentRequest->getPayload(), $credentials);
        if (!$notification instanceof Notification) {
            $this->logger->warning('Rejected Paynow notification with an invalid signature or body.', ['payment_id' => $payment->getId()]);
            $this->failRequest($paymentRequest, 'Invalid notification signature or body.');

            return;
        }

        $this->paymentLocker->lock($payment);

        if (!PaymentDetails::of($payment)->hasPayment($notification->paymentId)) {
            $this->logger->critical('Paynow notification is for a payment that is not linked to this Sylius payment.', [
                'payment_id' => $payment->getId(),
                'paynow_payment_id' => $notification->paymentId,
                'external_id' => $notification->externalId,
            ]);
            $this->failRequest($paymentRequest, 'Paynow payment is not linked to this payment.');

            return;
        }

        try {
            $result = $this->synchronizer->synchronize($payment, $notification->paymentId, $credentials, $notification->externalId);
        } catch (PaynowApiException $exception) {
            // Rejected credentials are fixed by the merchant, so Paynow should keep retrying until then.
            if ($exception->isTransient() || $exception->isAuthenticationFailure()) {
                throw $exception;
            }

            $this->failRequest($paymentRequest, $exception->getMessage());

            return;
        }

        if (PaymentStateApplierInterface::RESULT_COMPLETED === $result) {
            $this->restorePaidMethod($payment, $method, $notification->paymentId);
        }
        $this->closeCaptureRequests($this->paymentRequestRepository, $payment, $notification->paymentId);

        $this->completeRequest($paymentRequest, [
            'payment_id' => $notification->paymentId,
            'result' => $result,
            'payment_state' => $payment->getState(),
        ]);
    }
}
