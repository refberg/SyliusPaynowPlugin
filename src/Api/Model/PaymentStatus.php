<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Api\Model;

use function in_array;

/**
 * The status stays a string: Paynow may add statuses, and an unknown one must not break reading the payment.
 */
final readonly class PaymentStatus
{
    public const STATUS_NEW = 'NEW';

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_CONFIRMED = 'CONFIRMED';

    public const STATUS_REJECTED = 'REJECTED';

    public const STATUS_ERROR = 'ERROR';

    public const STATUS_EXPIRED = 'EXPIRED';

    public const STATUS_ABANDONED = 'ABANDONED';

    public const STATUS_CANCELLED = 'CANCELLED';

    public const STATUS_WAITING_FOR_CONFIRMATION = 'WAITING_FOR_CONFIRMATION';

    public function __construct(
        public string $paymentId,
        public string $status,
    ) {
    }

    public static function isFailed(?string $status): bool
    {
        return in_array($status, [self::STATUS_REJECTED, self::STATUS_ERROR, self::STATUS_EXPIRED, self::STATUS_ABANDONED, self::STATUS_CANCELLED], true);
    }

    /**
     * No further payment is expected for a Paynow payment in this status.
     */
    public static function isClosed(?string $status): bool
    {
        return in_array($status, [self::STATUS_CONFIRMED, self::STATUS_EXPIRED, self::STATUS_ABANDONED, self::STATUS_CANCELLED], true);
    }
}
