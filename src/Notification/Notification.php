<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Notification;

/**
 * A Paynow notification whose signature has been verified.
 *
 * Only the identifiers are used: the payment status is always read again from the Paynow API.
 */
final readonly class Notification
{
    public function __construct(
        public string $paymentId,
        public string $externalId,
    ) {
    }
}
