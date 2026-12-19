<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Api;

use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentCreated;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;

interface PaynowClientInterface
{
    /**
     * Creates a payment (POST /v3/payments). Repeating the call with the same idempotency key returns the same payment.
     *
     * @param array<string, mixed> $payment request body: amount, externalId, description, buyer.email and optional fields
     *
     * @throws PaynowException
     */
    public function createPayment(PaynowCredentials $credentials, array $payment, string $idempotencyKey): PaymentCreated;

    /**
     * @throws PaynowException
     */
    public function getPaymentStatus(PaynowCredentials $credentials, string $paymentId): PaymentStatus;

    /**
     * Expires the given payment, or the latest payment created from it by Paynow payment recovery
     * (PATCH /v3/payments/{paymentId}/expire with expireRecoveredPayments: true), so the buyer cannot pay it any more.
     * No exception does not prove the payment expired: only a status read or a notification confirms it.
     *
     * @throws PaynowException
     */
    public function expirePayment(PaynowCredentials $credentials, string $paymentId): void;

    /**
     * Requests a refund of the given CONFIRMED payment (POST /v3/payments/{paymentId}/refunds), in grosze of the payment currency.
     *
     * @throws PaynowException
     */
    public function createRefund(PaynowCredentials $credentials, string $paymentId, int $amount, string $idempotencyKey, ?string $notificationUrl = null): RefundStatus;

    /**
     * @throws PaynowException
     */
    public function getRefundStatus(PaynowCredentials $credentials, string $refundId): RefundStatus;
}
