<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Order;

use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Sylius\Component\Payment\Model\PaymentInterface;

interface PaymentValidatorInterface
{
    /**
     * @param string|null $expectedExternalId Paynow externalId from a signed notification, when there is one
     *
     * @return list<string> problems found, empty when the Paynow payment matches the Sylius payment
     */
    public function validate(PaymentStatus $status, PaymentInterface $payment, ?string $expectedExternalId = null): array;
}
