<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\CommandHandler;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Command\CancelPaymentRequest;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use function implode;
use function sprintf;

/**
 * Expires every Paynow payment of the payment that may still be paid, after the payment was cancelled in Sylius
 * (e.g. by an administrator). Without it the customer could still pay a cancelled order. A successful expire request
 * does not prove the payment expired, so its status is read back.
 *
 * @internal
 */
final readonly class CancelPaymentRequestHandler
{
    use PaymentRequestHandlerTrait;

    /**
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private CredentialsResolverInterface $credentialsResolver,
        private PaynowClientInterface $client,
        private PaymentLockerInterface $paymentLocker,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
        private ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
    ) {
    }

    public function __invoke(CancelPaymentRequest $command): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($command);
        if (PaymentRequestInterface::STATE_NEW !== $paymentRequest->getState()) {
            return;
        }

        $payment = self::corePayment($paymentRequest);

        $method = $paymentRequest->getMethod();

        try {
            $credentials = $this->credentialsResolver->resolve($method);
        } catch (InvalidConfigurationException $exception) {
            $this->failRequest($paymentRequest, $exception->getMessage());

            return;
        }

        $this->paymentLocker->lock($payment);
        if (PaymentInterface::STATE_CANCELLED !== $payment->getState()) {
            $this->failRequest($paymentRequest, sprintf('Payment in state "%s" cannot be cancelled.', (string) $payment->getState()));

            return;
        }

        $details = PaymentDetails::of($payment);

        $expired = [];
        $errors = [];
        foreach ($details->getOpenPaymentIds() as $paymentId) {
            try {
                $paynowPaymentMethod = $this->methodOfPaynowPayment($this->paymentMethodRepository, $details, $paymentId, $method);
                $paymentCredentials = $paynowPaymentMethod === $method ? $credentials : $this->credentialsResolver->resolve($paynowPaymentMethod);
                $this->client->expirePayment($paymentCredentials, $paymentId);
                $status = $this->client->getPaymentStatus($paymentCredentials, $paymentId)->status;
                if (PaymentStatus::STATUS_EXPIRED === $status) {
                    $details->recordStatus($paymentId, PaymentStatus::STATUS_EXPIRED);
                    $expired[] = $paymentId;

                    continue;
                }

                $reason = sprintf('Paynow payment "%s" is "%s" after the expire request.', $paymentId, $status);
            } catch (PaynowException|InvalidConfigurationException $exception) {
                $reason = $exception->getMessage();
            }

            $errors[] = $reason;
            $this->logger->error('Could not expire Paynow payment; check it in the Paynow panel.', [
                'payment_id' => $payment->getId(),
                'paynow_payment_id' => $paymentId,
                'reason' => $reason,
            ]);
        }
        $details->save();

        if ([] !== $errors) {
            $this->failRequest($paymentRequest, implode(' ', $errors));

            return;
        }

        $this->completeRequest($paymentRequest, ['expired_payment_ids' => $expired]);
    }
}
