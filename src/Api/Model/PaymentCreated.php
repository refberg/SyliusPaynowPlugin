<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Api\Model;

final readonly class PaymentCreated
{
    public function __construct(
        public string $paymentId,
        public string $status,
        public ?string $redirectUrl,
    ) {
    }
}
