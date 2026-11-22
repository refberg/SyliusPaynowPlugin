<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Payment;

use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Sylius\Component\Payment\Model\PaymentInterface;
use function is_array;
use function is_int;
use function is_string;

/**
 * Typed access to the Paynow data stored in Payment::$details[PaynowGateway::DETAILS_KEY].
 *
 * Shape:
 *   payments:           map Paynow paymentId => {external_id, amount, currency, status}
 *   current_payment_id: Paynow payment created most recently for this payment
 *
 * Amount and currency are the ones sent to Paynow, so later reads can be compared with them.
 * Only scalars and arrays are stored, so the data stays JSON-serializable.
 */
final class PaymentDetails
{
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

    public function addPayment(string $paymentId, string $externalId, int $amount, string $currency, string $status): void
    {
        $payments = $this->payments();
        $payments[$paymentId] = [
            'external_id' => $externalId,
            'amount' => $amount,
            'currency' => $currency,
            'status' => $status,
        ];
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
