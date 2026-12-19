<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Notification;

/**
 * A Paynow refund notification whose signature has been verified.
 *
 * The notified status only decides whether to retry: the refund status is always read again from the Paynow API.
 */
final readonly class RefundNotification
{
    public function __construct(
        public string $refundId,
        public ?string $notifiedStatus,
    ) {
    }
}
