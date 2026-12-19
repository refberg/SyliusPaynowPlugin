<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\CommandHandler;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Command\StatusPaymentRequest;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentSynchronizerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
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
     */
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private CredentialsResolverInterface $credentialsResolver,
        private PaymentSynchronizerInterface $synchronizer,
        private PaymentLockerInterface $paymentLocker,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
        private ?PaymentRequestRepositoryInterface $paymentRequestRepository = null,
    ) {
    }

    public function __invoke(StatusPaymentRequest $command): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($command);
        $payment = self::corePayment($paymentRequest);

        try {
            $method = $paymentRequest->getMethod();
            $credentials = $this->credentialsResolver->resolve($method);
            $this->paymentLocker->lock($payment);

            foreach (array_slice(PaymentDetails::of($payment)->getOpenPaymentIds(), 0, self::MAX_CHECKED_PAYMENTS) as $paymentId) {
                if (PaymentStateApplierInterface::RESULT_COMPLETED === $this->synchronizer->synchronize($payment, $paymentId, $credentials)) {
                    $this->restorePaidMethod($payment, $method, $paymentId);
                }
            }
            $this->closeCaptureRequests($this->paymentRequestRepository, $payment);
        } catch (PaynowException|InvalidConfigurationException $exception) {
            $this->logger->warning('Could not check Paynow payment status.', [
                'payment_id' => $payment->getId(),
                'reason' => $exception->getMessage(),
            ]);
            $this->failRequest($paymentRequest, $exception->getMessage());

            return;
        }

        $details = PaymentDetails::of($payment);
        $currentPaymentId = $details->getCurrentPaymentId();

        $this->completeRequest($paymentRequest, [
            'payment_state' => $payment->getState(),
            'payment_id' => $currentPaymentId,
            'paynow_status' => null !== $currentPaymentId ? $details->getStatus($currentPaymentId) : null,
        ]);
    }
}
