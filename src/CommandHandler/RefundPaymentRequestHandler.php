<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\CommandHandler;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Command\RefundPaymentRequest;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\Payment\PaymentLockerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use function sprintf;

/**
 * Requests a full refund of the Paynow payment that paid the payment, after the payment was refunded in Sylius.
 *
 * The Idempotency-Key is the payment request ID, so a redelivered request does not create a second refund in Paynow.
 * Refunds made in the Paynow panel are not subtracted: Paynow does not notify the plugin about them.
 * The notificationUrl carries the externalId, because Paynow refund notifications name only the refund.
 *
 * @internal
 */
final readonly class RefundPaymentRequestHandler
{
    use PaymentRequestHandlerTrait;

    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private CredentialsResolverInterface $credentialsResolver,
        private PaynowClientInterface $client,
        private PaymentLockerInterface $paymentLocker,
        private UrlGeneratorInterface $urlGenerator,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(RefundPaymentRequest $command): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($command);
        if (PaymentRequestInterface::STATE_NEW !== $paymentRequest->getState()) {
            return;
        }

        $payment = self::corePayment($paymentRequest);

        try {
            $credentials = $this->credentialsResolver->resolve($paymentRequest->getMethod());
        } catch (InvalidConfigurationException $exception) {
            $this->failRequest($paymentRequest, $exception->getMessage());

            return;
        }

        $this->paymentLocker->lock($payment);
        if (PaymentInterface::STATE_REFUNDED !== $payment->getState()) {
            $this->failRequest($paymentRequest, sprintf('Payment in state "%s" cannot be refunded.', (string) $payment->getState()));

            return;
        }

        $details = PaymentDetails::of($payment);

        $paymentId = $details->getCompletedPaymentId();
        if (null === $paymentId) {
            $this->logger->error('Paynow refund not requested: the payment was not completed through Paynow.', ['payment_id' => $payment->getId()]);
            $this->failRequest($paymentRequest, 'No completed Paynow payment for this payment.');

            return;
        }

        if ($details->hasActiveRefund()) {
            $this->completeRequest($paymentRequest, ['payment_id' => $paymentId, 'already_requested' => true]);

            return;
        }

        $amount = $details->getAmount($paymentId);
        if (null === $amount || $amount !== $payment->getAmount() || $details->getCurrency($paymentId) !== $payment->getCurrencyCode()) {
            $this->logger->error('Paynow refund not requested: the paid Paynow payment does not match the payment amount or currency.', [
                'payment_id' => $payment->getId(),
                'paynow_payment_id' => $paymentId,
            ]);
            $this->failRequest($paymentRequest, 'Paid Paynow payment does not match the payment amount or currency.');

            return;
        }

        $externalId = $details->getExternalId($paymentId);
        if (null === $externalId) {
            $this->failRequest($paymentRequest, 'Paid Paynow payment has no externalId.');

            return;
        }

        $notificationUrl = $this->urlGenerator->generate(
            'sylius_payment_method_notify',
            ['code' => $paymentRequest->getMethod()->getCode(), 'externalId' => $externalId],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
        $requestId = (string) $paymentRequest->getId();

        try {
            $refund = $this->client->createRefund($credentials, $paymentId, $amount, $requestId, $notificationUrl);
        } catch (PaynowException $exception) {
            $this->logger->error('Paynow refund request failed; check in the Paynow panel whether the refund exists before refunding manually.', [
                'payment_id' => $payment->getId(),
                'paynow_payment_id' => $paymentId,
                'reason' => $exception->getMessage(),
            ]);
            $this->failRequest($paymentRequest, $exception->getMessage());

            return;
        }

        $details->addRefund($refund->refundId, $requestId, $amount, $refund->status);
        $details->save();

        $this->completeRequest($paymentRequest, [
            'payment_id' => $paymentId,
            'refund_id' => $refund->refundId,
            'refund_status' => $refund->status,
        ]);
    }
}
