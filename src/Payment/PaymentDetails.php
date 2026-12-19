<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Payment;

use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Sylius\Component\Payment\Model\PaymentInterface;
use function array_reverse;
use function is_array;
use function is_int;
use function is_string;

/**
 * Typed access to the Paynow data stored in Payment::$details[PaynowGateway::DETAILS_KEY].
 *
 * Shape:
 *   payments:             map Paynow paymentId => {external_id, amount, currency, status, method_code}
 *                         (method_code: payment method that created the Paynow payment; missing in older payments)
 *   current_payment_id:   Paynow payment created most recently for this payment
 *   completed_payment_id: Paynow payment that completed this payment
 *   warnings:             list of {type, payment_id}
 *   refunds:              map Paynow refundId => {request_id, amount, status} of refunds requested from Sylius
 *
 * Amount and currency are the ones sent to Paynow, so later reads can be compared with them.
 * Only scalars and arrays are stored, so the data stays JSON-serializable.
 */
final class PaymentDetails
{
    public const WARNING_DUPLICATE_PAYMENT = 'duplicate_payment';

    public const WARNING_LATE_PAYMENT = 'payment_completed_after_failure';

    public const WARNING_PAYMENT_METHOD_CHANGED = 'paid_with_previous_payment_method';

    /** @var array<array-key, mixed> */
    private array $data;

    private function __construct(private readonly PaymentInterface $payment)
    {
        $data = $payment->getDetails()[PaynowGateway::DETAILS_KEY] ?? [];
        $this->data = is_array($data) ? $data : [];
    }

    public static function of(PaymentInterface $payment): self
    {
        return new self($payment);
    }

    public function save(): void
    {
        $details = $this->payment->getDetails();
        $details[PaynowGateway::DETAILS_KEY] = $this->data;
        $this->payment->setDetails($details);
    }

    public function addPayment(string $paymentId, string $externalId, int $amount, string $currency, string $status, ?string $methodCode = null): void
    {
        $payments = $this->payments();
        $payments[$paymentId] = [
            'external_id' => $externalId,
            'amount' => $amount,
            'currency' => $currency,
            'status' => $status,
        ];
        if (null !== $methodCode) {
            $payments[$paymentId]['method_code'] = $methodCode;
        }
        $this->data['payments'] = $payments;
        $this->data['current_payment_id'] = $paymentId;
    }

    public function hasPayment(string $paymentId): bool
    {
        return isset($this->payments()[$paymentId]);
    }

    public function getExternalId(string $paymentId): ?string
    {
        return $this->string($paymentId, 'external_id');
    }

    public function getMethodCode(string $paymentId): ?string
    {
        return $this->string($paymentId, 'method_code');
    }

    public function getAmount(string $paymentId): ?int
    {
        $value = $this->payments()[$paymentId]['amount'] ?? null;

        return is_int($value) ? $value : null;
    }

    public function getCurrency(string $paymentId): ?string
    {
        return $this->string($paymentId, 'currency');
    }

    public function getStatus(string $paymentId): ?string
    {
        return $this->string($paymentId, 'status');
    }

    public function getCurrentPaymentId(): ?string
    {
        $value = $this->data['current_payment_id'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Records the latest known status of a Paynow payment of this payment. CONFIRMED is final and never replaced.
     */
    public function recordStatus(string $paymentId, string $status): void
    {
        $payments = $this->payments();
        if (!isset($payments[$paymentId]) || PaymentStatus::STATUS_CONFIRMED === ($payments[$paymentId]['status'] ?? null)) {
            return;
        }

        $payments[$paymentId]['status'] = $status;
        $this->data['payments'] = $payments;
    }

    /**
     * @return list<string> IDs of Paynow payments that may still be paid, newest first
     */
    public function getOpenPaymentIds(): array
    {
        $open = [];
        foreach ($this->payments() as $paymentId => $payment) {
            $status = $payment['status'] ?? null;
            if (!PaymentStatus::isClosed(is_string($status) ? $status : null)) {
                $open[] = (string) $paymentId;
            }
        }

        return array_reverse($open);
    }

    public function getCompletedPaymentId(): ?string
    {
        $value = $this->data['completed_payment_id'] ?? null;

        return is_string($value) ? $value : null;
    }

    public function setCompletedPaymentId(string $paymentId): void
    {
        $this->data['completed_payment_id'] = $paymentId;
    }

    public function addWarning(string $type, string $paymentId): void
    {
        $warnings = $this->warnings();
        foreach ($warnings as $warning) {
            if ($warning['type'] === $type && $warning['payment_id'] === $paymentId) {
                return;
            }
        }

        $warnings[] = ['type' => $type, 'payment_id' => $paymentId];
        $this->data['warnings'] = $warnings;
    }

    /**
     * @return list<array{type: string, payment_id: string}>
     */
    public function warnings(): array
    {
        $warnings = $this->data['warnings'] ?? [];
        if (!is_array($warnings)) {
            return [];
        }

        $result = [];
        foreach ($warnings as $warning) {
            if (is_array($warning) && is_string($warning['type'] ?? null) && is_string($warning['payment_id'] ?? null)) {
                $result[] = ['type' => $warning['type'], 'payment_id' => $warning['payment_id']];
            }
        }

        return $result;
    }

    public function addRefund(string $refundId, string $requestId, int $amount, string $status): void
    {
        $refunds = $this->refunds();
        $refunds[$refundId] = ['request_id' => $requestId, 'amount' => $amount, 'status' => $status];
        $this->data['refunds'] = $refunds;
    }

    public function hasRefund(string $refundId): bool
    {
        return isset($this->refunds()[$refundId]);
    }

    public function getRefundStatus(string $refundId): ?string
    {
        return $this->refunds()[$refundId]['status'] ?? null;
    }

    /**
     * Records the latest known status of a refund requested from Sylius. A final status is never replaced.
     *
     * @return bool whether the status changed
     */
    public function recordRefundStatus(string $refundId, string $status): bool
    {
        $refunds = $this->refunds();
        if (!isset($refunds[$refundId]) || RefundStatus::isFinal($refunds[$refundId]['status']) || $refunds[$refundId]['status'] === $status) {
            return false;
        }

        $refunds[$refundId]['status'] = $status;
        $this->data['refunds'] = $refunds;

        return true;
    }

    public function hasActiveRefund(): bool
    {
        foreach ($this->refunds() as $refund) {
            if (!RefundStatus::isUnsuccessful($refund['status'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array{request_id: string, amount: int, status: string}>
     */
    public function refunds(): array
    {
        $refunds = $this->data['refunds'] ?? [];
        if (!is_array($refunds)) {
            return [];
        }

        $result = [];
        foreach ($refunds as $refundId => $refund) {
            if (is_array($refund) && is_string($refund['request_id'] ?? null) && is_int($refund['amount'] ?? null) && is_string($refund['status'] ?? null)) {
                $result[(string) $refundId] = ['request_id' => $refund['request_id'], 'amount' => $refund['amount'], 'status' => $refund['status']];
            }
        }

        return $result;
    }

    private function string(string $paymentId, string $field): ?string
    {
        $value = $this->payments()[$paymentId][$field] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @return array<array-key, array<array-key, mixed>>
     */
    private function payments(): array
    {
        $payments = $this->data['payments'] ?? [];
        if (!is_array($payments)) {
            return [];
        }

        $result = [];
        foreach ($payments as $key => $payment) {
            if (is_array($payment)) {
                $result[$key] = $payment;
            }
        }

        return $result;
    }
}
