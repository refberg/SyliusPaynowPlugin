<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Payment;

use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Sylius\Component\Payment\Model\PaymentInterface;

/**
 * Input must be a status that was read from the Paynow API and validated against the payment.
 * Rules must be monotonic, so duplicated or out-of-order notifications cannot change the outcome
 * and the order is never paid twice.
 */
interface PaymentStateApplierInterface
{
    public const RESULT_COMPLETED = 'completed';

    public const RESULT_UNCHANGED = 'unchanged';

    public const RESULT_WARNING = 'warning';

    /**
     * @return string one of self::RESULT_*
     */
    public function apply(PaymentInterface $payment, PaymentStatus $status): string;
}
