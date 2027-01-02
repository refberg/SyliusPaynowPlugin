<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\CommandHandler;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowTransportException;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Command\StatusPaymentRequest;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use function array_slice;

/**
 * Runs when the customer comes back from Paynow (after-pay) or when an API client asks for the status.
 *
 * The state is read from GET /v3/payments/{paymentId}/status; query parameters of the return URL are ignored.
 * A confirmed payment is completed here as well, so the order is paid even when no notification arrives.
 *
 * @internal
 */
final readonly class StatusPaymentRequestHandler
{
    use PaymentRequestHandlerTrait;

    /** Only the newest open Paynow payments are checked, so a payment with many attempts stays fast. */
    private const MAX_CHECKED_PAYMENTS = 3;

    /**
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private CredentialsResolverInterface $credentialsResolver,
        private PaymentSynchronizerInterface $synchronizer,
        private PaynowClientInterface $client,
        private PaymentLockerInterface $paymentLocker,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
        private ?PaymentRequestRepositoryInterface $paymentRequestRepository = null,
        private ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
    ) {
    }

    public function __invoke(StatusPaymentRequest $command): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($command);
        $payment = self::corePayment($paymentRequest);
        $paid = null;
        $firstError = null;

        try {
            $method = $paymentRequest->getMethod();
            $credentials = $this->credentialsResolver->resolve($method);
            $this->paymentLocker->lock($payment);

            $details = PaymentDetails::of($payment);
            foreach (array_slice($details->getOpenPaymentIds(), 0, self::MAX_CHECKED_PAYMENTS) as $paymentId) {
                $paynowPaymentMethod = $this->methodOfPaynowPayment($this->paymentMethodRepository, $details, $paymentId, $method);

                try {
                    $paymentCredentials = $paynowPaymentMethod === $method ? $credentials : $this->credentialsResolver->resolve($paynowPaymentMethod);
                } catch (InvalidConfigurationException $exception) {
                    $this->logger->warning('Skipped Paynow payment status check: the payment method that created the Paynow payment is not usable.', [
                        'payment_id' => $payment->getId(),
                        'paynow_payment_id' => $paymentId,
                        'reason' => $exception->getMessage(),
                    ]);

                    continue;
                }

                try {
                    if (PaymentStateApplierInterface::RESULT_COMPLETED === $this->synchronizer->synchronize($payment, $paymentId, $paymentCredentials)) {
                        $paid = [$paynowPaymentMethod, $paymentId];
                    }
                } catch (PaynowException $exception) {
                    $firstError ??= $exception;
                    // Every further timeout would keep the payment locked longer.
                    if ($exception instanceof PaynowTransportException) {
                        break;
                    }
                }
            }
            $this->closeCaptureRequests($this->paymentRequestRepository, $payment);
            if ($firstError instanceof PaynowException) {
                throw $firstError;
            }
        } catch (PaynowException|InvalidConfigurationException $exception) {
            $this->logger->warning('Could not check Paynow payment status.', [
                'payment_id' => $payment->getId(),
                'reason' => $exception->getMessage(),
            ]);
            $this->failRequest($paymentRequest, $exception->getMessage());
            if (null !== $paid) {
                $this->expireOtherPayments($this->synchronizer, $this->client, $this->credentialsResolver, $this->paymentMethodRepository, $payment, $paymentRequest->getMethod());
                $this->restorePaidMethod($this->paymentRequestRepository, $paymentRequest, $payment, ...$paid);
            }

            return;
        }

        $details = PaymentDetails::of($payment);
        $currentPaymentId = $details->getCurrentPaymentId();

        $this->completeRequest($paymentRequest, [
            'payment_state' => $payment->getState(),
            'payment_id' => $currentPaymentId,
            'paynow_status' => null !== $currentPaymentId ? $details->getStatus($currentPaymentId) : null,
        ]);
        if (null !== $paid) {
            $this->expireOtherPayments($this->synchronizer, $this->client, $this->credentialsResolver, $this->paymentMethodRepository, $payment, $paymentRequest->getMethod());
            $this->restorePaidMethod($this->paymentRequestRepository, $paymentRequest, $payment, ...$paid);
        }
    }
}
