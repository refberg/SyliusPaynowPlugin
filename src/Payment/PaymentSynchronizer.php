<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Payment;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Order\PaymentValidatorInterface;
use Sylius\Component\Payment\Model\PaymentInterface;

/**
 * Reads the status of one Paynow payment from the Paynow API, checks it against the Sylius payment and applies it.
 */
final readonly class PaymentSynchronizer implements PaymentSynchronizerInterface
{
    public function __construct(
        private PaynowClientInterface $client,
        private PaymentValidatorInterface $validator,
        private PaymentStateApplierInterface $stateApplier,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function synchronize(PaymentInterface $payment, string $paymentId, PaynowCredentials $credentials, ?string $notifiedExternalId = null): string
    {
        $status = $this->client->getPaymentStatus($credentials, $paymentId);

        $errors = $this->validator->validate($status, $payment, $notifiedExternalId);
        if ([] !== $errors) {
            $this->logger->error('Paynow payment does not match the Sylius payment; state not changed.', [
                'payment_id' => $payment->getId(),
                'paynow_payment_id' => $paymentId,
                'errors' => $errors,
            ]);

            return self::RESULT_INVALID;
        }

        return $this->stateApplier->apply($payment, $status);
    }
}
