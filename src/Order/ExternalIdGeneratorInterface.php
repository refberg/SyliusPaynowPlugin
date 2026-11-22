<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Order;

use InvalidArgumentException;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;

/**
 * Builds the Paynow "externalId" (the shop's ID of a payment, at most 100 characters).
 *
 * extractPaymentId() must read the payment ID back from any value returned by generate(): notifications are matched to payments by it.
 */
interface ExternalIdGeneratorInterface
{
    /**
     * @throws InvalidArgumentException
     */
    public function generate(PaymentInterface $payment, PaymentRequestInterface $paymentRequest): string;

    public function extractPaymentId(string $externalId): ?int;
}
