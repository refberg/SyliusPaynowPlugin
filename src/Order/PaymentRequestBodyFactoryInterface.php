<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Order;

use InvalidArgumentException;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;

interface PaymentRequestBodyFactoryInterface
{
    /**
     * Body of POST /v3/payments.
     *
     * @throws InvalidArgumentException
     *
     * @return array<string, mixed>
     */
    public function create(PaymentRequestInterface $paymentRequest, PaymentInterface $payment, string $externalId): array;
}
