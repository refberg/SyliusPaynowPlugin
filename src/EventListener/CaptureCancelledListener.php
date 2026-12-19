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
 * Asks Paynow to expire the payment of a capture request that Sylius cancelled (e.g. the customer switched
 * to another payment method), so the customer cannot pay it any more.
 *
 * It runs inside a Doctrine flush, so it writes nothing: the EXPIRED status is recorded only
 * by a notification or a status check.
 */
final readonly class CaptureCancelledListener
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
        if (
            !is_string($paymentId) ||
            !in_array(PaymentDetails::of($payment)->getStatus($paymentId), [PaymentStatus::STATUS_NEW, PaymentStatus::STATUS_PENDING], true) ||
            !$this->credentialsResolver->supports($paymentRequest->getMethod())
        ) {
            return;
        }

        try {
            $this->client->expirePayment($this->credentialsResolver->resolve($paymentRequest->getMethod()), $paymentId);
        } catch (PaynowException|InvalidConfigurationException $exception) {
            $this->logger->warning('Could not expire the Paynow payment of a cancelled payment request; check it in the Paynow panel.', [
                'payment_id' => $payment->getId(),
                'paynow_payment_id' => $paymentId,
                'reason' => $exception->getMessage(),
            ]);

            return;
        }

        $this->logger->info('Requested expiry of the Paynow payment of a cancelled payment request.', [
            'payment_id' => $payment->getId(),
            'paynow_payment_id' => $paymentId,
        ]);
    }
}
