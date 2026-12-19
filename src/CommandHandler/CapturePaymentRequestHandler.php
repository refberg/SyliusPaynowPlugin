<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\CommandHandler;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Command\CapturePaymentRequest;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPaynowPlugin\Order\ExternalIdGeneratorInterface;
use Refberg\SyliusPaynowPlugin\Order\PaymentRequestBodyFactoryInterface;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use function in_array;
use function sprintf;

/**
 * Creates a Paynow payment and stores the paywall URL in the payment request response data.
 *
 * It never completes the payment: only a payment status read from the Paynow API can.
 *
 * @internal
 */
final readonly class CapturePaymentRequestHandler
{
    use PaymentRequestHandlerTrait;

    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private CredentialsResolverInterface $credentialsResolver,
        private PaynowClientInterface $client,
        private PaymentRequestBodyFactoryInterface $paymentRequestBodyFactory,
        private ExternalIdGeneratorInterface $externalIdGenerator,
        private PaymentLockerInterface $paymentLocker,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(CapturePaymentRequest $command): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($command);

        // A processing request already has a Paynow payment: re-sending the customer there is enough.
        if (PaymentRequestInterface::STATE_NEW !== $paymentRequest->getState()) {
            return;
        }

        $payment = self::corePayment($paymentRequest);

        try {
            $credentials = $this->credentialsResolver->resolve($paymentRequest->getMethod());
            $this->paymentLocker->lock($payment);
            if (PaymentInterface::STATE_NEW !== $payment->getState()) {
                $this->failRequest($paymentRequest, sprintf('Payment in state "%s" cannot be paid.', (string) $payment->getState()));

                return;
            }

            $externalId = $this->externalIdGenerator->generate($payment, $paymentRequest);
            $body = $this->paymentRequestBodyFactory->create($paymentRequest, $payment, $externalId);
            $created = $this->client->createPayment($credentials, $body, (string) $paymentRequest->getId());
        } catch (PaynowException|InvalidConfigurationException|InvalidArgumentException $exception) {
            $this->logger->warning('Could not create Paynow payment.', [
                'payment_id' => $payment->getId(),
                'reason' => $exception->getMessage(),
            ]);
            $this->failRequest($paymentRequest, $exception->getMessage());

            return;
        }

        if (null === $created->redirectUrl || !in_array($created->status, [PaymentStatus::STATUS_NEW, PaymentStatus::STATUS_PENDING], true)) {
            $this->logger->warning('Paynow created a payment that cannot be paid.', [
                'payment_id' => $payment->getId(),
                'paynow_payment_id' => $created->paymentId,
                'status' => $created->status,
            ]);
            $this->failRequest($paymentRequest, 'Paynow payment cannot be paid.');

            return;
        }

        $details = PaymentDetails::of($payment);
        $details->addPayment($created->paymentId, $externalId, (int) $payment->getAmount(), (string) $payment->getCurrencyCode(), $created->status, $paymentRequest->getMethod()->getCode());
        $details->save();

        $paymentRequest->setResponseData([
            'redirect_url' => $created->redirectUrl,
            'payment_id' => $created->paymentId,
            'external_id' => $externalId,
        ]);
        $this->transitionRequest($paymentRequest, PaymentRequestTransitions::TRANSITION_PROCESS);
    }
}
