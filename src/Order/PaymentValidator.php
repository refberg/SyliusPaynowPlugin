<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Order;

use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Sylius\Component\Payment\Model\PaymentInterface;

/**
 * Checks that a payment status read from the Paynow API really belongs to the given Sylius payment.
 *
 * The status response has no amount or currency, so they are compared with the ones sent to Paynow
 * when the payment was created.
 */
final readonly class PaymentValidator implements PaymentValidatorInterface
{
    public function validate(PaymentStatus $status, PaymentInterface $payment, ?string $expectedExternalId = null): array
    {
        $details = PaymentDetails::of($payment);
        $errors = [];

        if (!$details->hasPayment($status->paymentId)) {
            $errors[] = 'Paynow payment is not linked to this payment';
        }

        $amount = $details->getAmount($status->paymentId);
        if (null === $amount || $amount !== $payment->getAmount()) {
            $errors[] = 'amount does not match';
        }

        $currency = $details->getCurrency($status->paymentId);
        if (null === $currency || $currency !== $payment->getCurrencyCode()) {
            $errors[] = 'currency does not match';
        }

        if (null !== $expectedExternalId && $details->getExternalId($status->paymentId) !== $expectedExternalId) {
            $errors[] = 'externalId does not match';
        }

        return $errors;
    }
}
