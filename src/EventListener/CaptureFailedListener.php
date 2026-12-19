<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\EventListener;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use function in_array;
use function is_string;

/**
 * Asks Paynow to expire a REJECTED or ERROR payment of a failed capture request: Paynow payment recovery would
 * otherwise let the customer retry it as a new Paynow payment that the plugin does not know. The customer pays
 * again from the shop instead.
 *
 * A Paynow error is only logged, so it never blocks the response to a notification or the customer's return.
 * It writes nothing: the EXPIRED status is recorded only by a notification or a status check.
 */
final readonly class CaptureFailedListener
{
    public function __construct(
        private CredentialsResolverInterface $credentialsResolver,
        private PaynowClientInterface $client,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(CompletedEvent $event): void
    {
        $paymentRequest = $event->getSubject();
        if (
            !$paymentRequest instanceof PaymentRequestInterface ||
            !in_array($paymentRequest->getAction(), [PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::ACTION_AUTHORIZE], true)
        ) {
            return;
        }

        $paymentId = $paymentRequest->getResponseData()['payment_id'] ?? null;
        $payment = $paymentRequest->getPayment();
        if (!is_string($paymentId)) {
            return;
        }

        $status = PaymentDetails::of($payment)->getStatus($paymentId);
        if (
            !in_array($status, [PaymentStatus::STATUS_REJECTED, PaymentStatus::STATUS_ERROR], true) ||
            !$this->credentialsResolver->supports($paymentRequest->getMethod())
        ) {
            return;
        }

        try {
            $this->client->expirePayment($this->credentialsResolver->resolve($paymentRequest->getMethod()), $paymentId);
        } catch (PaynowException|InvalidConfigurationException $exception) {
            $this->logger->warning('Could not expire the rejected Paynow payment, so the customer may retry it in Paynow; check it in the Paynow panel.', [
                'payment_id' => $payment->getId(),
                'paynow_payment_id' => $paymentId,
                'status' => $status,
                'reason' => $exception->getMessage(),
            ]);

            return;
        }

        $this->logger->info('Requested expiry of the rejected Paynow payment of a failed payment request.', [
            'payment_id' => $payment->getId(),
            'paynow_payment_id' => $paymentId,
            'status' => $status,
        ]);
    }
}
