<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Api\Model;

use function in_array;

/**
 * The status stays a string: Paynow may add statuses, and an unknown one must not break reading the refund.
 */
final readonly class RefundStatus
{
    public const STATUS_NEW = 'NEW';

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_SUCCESSFUL = 'SUCCESSFUL';

    public const STATUS_FAILED = 'FAILED';

    public const STATUS_CANCELLED = 'CANCELLED';

    public function __construct(
        public string $refundId,
        public string $status,
    ) {
    }

    public static function isFinal(?string $status): bool
    {
        return in_array($status, [self::STATUS_SUCCESSFUL, self::STATUS_FAILED, self::STATUS_CANCELLED], true);
    }

    /**
     * No money was or will be returned to the buyer for a refund in this status.
     */
    public static function isUnsuccessful(?string $status): bool
    {
        return in_array($status, [self::STATUS_FAILED, self::STATUS_CANCELLED], true);
    }
}
