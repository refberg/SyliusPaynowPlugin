<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\CommandHandler;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Command\NotifyPaymentRequest;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Notification\NotificationParserInterface;
use Refberg\SyliusPaynowPlugin\Notification\RefundNotification;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;

/**
 * Handles a Paynow payment or refund notification stored by Sylius' notify endpoint.
 *
 * The signature is verified against the stored raw body, then the status is read from the Paynow API,
 * so the status in the notification body is never trusted and a stale or replayed notification cannot
 * move the payment backwards. A refund status is only recorded: the payment is already refunded in Sylius.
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
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private CredentialsResolverInterface $credentialsResolver,
        private NotificationParserInterface $notificationParser,
        private PaymentSynchronizerInterface $synchronizer,
        private PaynowClientInterface $client,
        private PaymentLockerInterface $paymentLocker,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
        private ?PaymentRequestRepositoryInterface $paymentRequestRepository = null,
        private ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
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
        if (null === $notification) {
            $this->logger->warning('Rejected Paynow notification with an invalid signature or body.', ['payment_id' => $payment->getId()]);
            $this->failRequest($paymentRequest, 'Invalid notification signature or body.');

            return;
        }

        $this->paymentLocker->lock($payment);

        if ($notification instanceof RefundNotification) {
            $this->handleRefund($paymentRequest, $payment, $notification, $credentials);

            return;
        }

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
            $this->failOrRethrow($paymentRequest, $exception, ['payment_id' => $payment->getId(), 'paynow_payment_id' => $notification->paymentId]);

            return;
        }

        $this->closeCaptureRequests($this->paymentRequestRepository, $payment, $notification->paymentId);

        $this->completeRequest($paymentRequest, [
            'type' => 'payment',
            'payment_id' => $notification->paymentId,
            'result' => $result,
            'payment_state' => $payment->getState(),
        ]);

        if (PaymentStateApplierInterface::RESULT_COMPLETED === $result) {
            $paidMethod = $this->methodOfPaynowPayment($this->paymentMethodRepository, PaymentDetails::of($payment), $notification->paymentId, $method);
            $this->expireOtherPayments($this->synchronizer, $this->client, $this->credentialsResolver, $this->paymentMethodRepository, $payment, $method);
            $this->restorePaidMethod($this->paymentRequestRepository, $paymentRequest, $payment, $paidMethod, $notification->paymentId);
        }
    }

    private function handleRefund(PaymentRequestInterface $paymentRequest, PaymentInterface $payment, RefundNotification $notification, PaynowCredentials $credentials): void
    {
        $details = PaymentDetails::of($payment);
        // The notification may come before the refund payment request commits the refund ID, so Paynow retries it.
        if (!$details->hasRefund($notification->refundId)) {
            $this->logger->warning('Paynow refund notification is for a refund not recorded on this payment; the notification will be retried. If a refund request for this payment failed (timeout, HTTP 5xx), check the refund in the Paynow panel.', [
                'payment_id' => $payment->getId(),
                'paynow_refund_id' => $notification->refundId,
            ]);

            throw new PaynowApiException('Paynow refund is not recorded on this payment yet.', 503);
        }

        try {
            $refund = $this->client->getRefundStatus($credentials, $notification->refundId);
        } catch (PaynowApiException $exception) {
            $this->failOrRethrow($paymentRequest, $exception, ['payment_id' => $payment->getId(), 'paynow_refund_id' => $notification->refundId]);

            return;
        }

        // The body only decides to try later: Paynow may notify before its API shows the final status.
        if (RefundStatus::isFinal($notification->notifiedStatus) && !RefundStatus::isFinal($refund->status)) {
            $this->logger->warning('Paynow API does not show the notified final refund status yet; the notification will be retried.', [
                'payment_id' => $payment->getId(),
                'paynow_refund_id' => $refund->refundId,
                'notified_status' => $notification->notifiedStatus,
                'api_status' => $refund->status,
            ]);

            throw new PaynowApiException('Paynow API does not show the notified final refund status yet.', 503);
        }

        if ($details->recordRefundStatus($refund->refundId, $refund->status)) {
            $details->save();

            if (RefundStatus::isUnsuccessful($refund->status)) {
                $this->logger->error('Paynow refund failed or was cancelled; refund the payment manually in the Paynow panel.', [
                    'payment_id' => $payment->getId(),
                    'paynow_refund_id' => $refund->refundId,
                    'status' => $refund->status,
                ]);
            }
        }

        $this->completeRequest($paymentRequest, [
            'type' => 'refund',
            'refund_id' => $refund->refundId,
            'refund_status' => $refund->status,
        ]);
    }

    /**
     * @param array<string, mixed> $logContext
     *
     * @throws PaynowApiException
     */
    private function failOrRethrow(PaymentRequestInterface $paymentRequest, PaynowApiException $exception, array $logContext): void
    {
        // The plugin created this payment or refund in Paynow, whose API may answer 404 right after the creation.
        if ($exception->isNotFound()) {
            $this->logger->warning('Paynow API does not find the notified payment or refund; the notification will be retried. If it repeats, check the API key of the payment method.', $logContext);

            throw $exception;
        }

        // Rejected credentials are fixed by the merchant, so Paynow should keep retrying until then.
        if ($exception->isTransient() || $exception->isAuthenticationFailure()) {
            throw $exception;
        }

        $this->failRequest($paymentRequest, $exception->getMessage());
    }
}
