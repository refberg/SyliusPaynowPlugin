<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Payment;

use Sylius\Component\Payment\Model\PaymentInterface;

interface PaymentLockerInterface
{
    public function lock(PaymentInterface $payment): void;
}
