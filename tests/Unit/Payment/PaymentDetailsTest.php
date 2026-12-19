<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Payment;

use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Sylius\Component\Core\Model\Payment;

final class PaymentDetailsTest extends TestCase
{
    public function test_data_is_kept_under_the_plugin_key_next_to_other_details(): void
    {
        $payment = new Payment();
        $payment->setDetails(['other' => 'kept']);
        $details = PaymentDetails::of($payment);
        $details->addPayment('P-1', 'order-1-3f2504e04f89', 1500, 'PLN', PaymentStatus::STATUS_NEW);
        $details->save();

        self::assertSame('kept', $payment->getDetails()['other']);
        self::assertSame([
            'payments' => ['P-1' => ['external_id' => 'order-1-3f2504e04f89', 'amount' => 1500, 'currency' => 'PLN', 'status' => 'NEW']],
            'current_payment_id' => 'P-1',
        ], $payment->getDetails()[PaynowGateway::DETAILS_KEY]);
    }

    public function test_saved_payment_is_read_back(): void
    {
        $payment = new Payment();
        $details = PaymentDetails::of($payment);
        $details->addPayment('P-1', 'order-1-3f2504e04f89', 1500, 'EUR', PaymentStatus::STATUS_PENDING);
        $details->save();

        $read = PaymentDetails::of($payment);
        self::assertTrue($read->hasPayment('P-1'));
        self::assertSame('order-1-3f2504e04f89', $read->getExternalId('P-1'));
        self::assertSame(1500, $read->getAmount('P-1'));
        self::assertSame('EUR', $read->getCurrency('P-1'));
        self::assertSame('PENDING', $read->getStatus('P-1'));
        self::assertSame('P-1', $read->getCurrentPaymentId());
    }

    public function test_payment_keeps_the_code_of_the_method_that_created_it(): void
    {
        $payment = new Payment();
        $details = PaymentDetails::of($payment);
        $details->addPayment('WITH_CODE', 'order-1-aaaaaaaaaaaa', 1500, 'PLN', PaymentStatus::STATUS_NEW, 'PAYNOW');
        $details->addPayment('WITHOUT_CODE', 'order-1-bbbbbbbbbbbb', 1500, 'PLN', PaymentStatus::STATUS_NEW);
        $details->save();

        $read = PaymentDetails::of($payment);
        self::assertSame('PAYNOW', $read->getMethodCode('WITH_CODE'));
        self::assertNull($read->getMethodCode('WITHOUT_CODE'));
        self::assertNull($read->getMethodCode('UNKNOWN'));
        $stored = $payment->getDetails()[PaynowGateway::DETAILS_KEY] ?? null;
        self::assertIsArray($stored);
        self::assertIsArray($stored['payments'] ?? null);
        self::assertIsArray($stored['payments']['WITHOUT_CODE'] ?? null);
        self::assertArrayNotHasKey('method_code', $stored['payments']['WITHOUT_CODE']);
    }

    public function test_next_payment_becomes_current_and_keeps_the_previous_one(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->addPayment('P-1', 'order-1-aaaaaaaaaaaa', 1500, 'PLN', PaymentStatus::STATUS_NEW);
        $details->addPayment('P-2', 'order-1-bbbbbbbbbbbb', 1500, 'PLN', PaymentStatus::STATUS_NEW);

        self::assertSame('P-2', $details->getCurrentPaymentId());
        self::assertSame('order-1-bbbbbbbbbbbb', $details->getExternalId('P-2'));
        self::assertTrue($details->hasPayment('P-1'));
        self::assertSame('order-1-aaaaaaaaaaaa', $details->getExternalId('P-1'));
    }

    public function test_unknown_payment_has_no_data(): void
    {
        $details = PaymentDetails::of(new Payment());

        self::assertFalse($details->hasPayment('P-9'));
        self::assertNull($details->getExternalId('P-9'));
        self::assertNull($details->getAmount('P-9'));
        self::assertNull($details->getCurrency('P-9'));
        self::assertNull($details->getStatus('P-9'));
        self::assertNull($details->getCurrentPaymentId());
    }

    public function test_status_is_recorded_only_for_a_known_payment(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->addPayment('P-1', 'order-1-3f2504e04f89', 1500, 'PLN', PaymentStatus::STATUS_NEW);

        $details->recordStatus('P-1', PaymentStatus::STATUS_PENDING);
        $details->recordStatus('P-9', PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(PaymentStatus::STATUS_PENDING, $details->getStatus('P-1'));
        self::assertFalse($details->hasPayment('P-9'));
    }

    public function test_confirmed_status_is_never_replaced(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->addPayment('P-1', 'order-1-3f2504e04f89', 1500, 'PLN', PaymentStatus::STATUS_NEW);

        $details->recordStatus('P-1', PaymentStatus::STATUS_CONFIRMED);
        $details->recordStatus('P-1', PaymentStatus::STATUS_PENDING);

        self::assertSame(PaymentStatus::STATUS_CONFIRMED, $details->getStatus('P-1'));
    }

    public function test_completed_payment_and_warnings_are_saved(): void
    {
        $payment = new Payment();
        $details = PaymentDetails::of($payment);
        self::assertNull($details->getCompletedPaymentId());
        self::assertSame([], $details->warnings());

        $details->setCompletedPaymentId('P-1');
        $details->addWarning(PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'P-2');
        $details->addWarning(PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'P-2');
        $details->addWarning(PaymentDetails::WARNING_LATE_PAYMENT, 'P-2');
        $details->addWarning(PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'P-3');
        $details->save();

        $read = PaymentDetails::of($payment);
        self::assertSame('P-1', $read->getCompletedPaymentId());
        self::assertSame([
            ['type' => 'duplicate_payment', 'payment_id' => 'P-2'],
            ['type' => 'payment_completed_after_failure', 'payment_id' => 'P-2'],
            ['type' => 'duplicate_payment', 'payment_id' => 'P-3'],
        ], $read->warnings());
    }

    public function test_open_payments_are_listed_newest_first_without_closed_ones(): void
    {
        $payment = new Payment();
        $details = PaymentDetails::of($payment);
        foreach (['P-1' => 'CONFIRMED', 'P-2' => 'REJECTED', 'P-3' => 'EXPIRED', 'P-4' => 'ABANDONED', 'P-5' => 'CANCELLED', 'P-6' => 'PENDING', 'P-7' => 'NEW', 'P-8' => 'ERROR'] as $paymentId => $status) {
            $details->addPayment($paymentId, 'order-1-3f2504e04f89', 1500, 'PLN', $status);
        }

        self::assertSame(['P-8', 'P-7', 'P-6', 'P-2'], $details->getOpenPaymentIds());
        self::assertSame([], PaymentDetails::of(new Payment())->getOpenPaymentIds());
    }

    public function test_refunds_are_saved_and_failed_or_cancelled_ones_are_not_active(): void
    {
        $payment = new Payment();
        $details = PaymentDetails::of($payment);
        self::assertSame([], $details->refunds());
        self::assertFalse($details->hasActiveRefund());

        $details->addRefund('R-1', 'request-1', 1500, RefundStatus::STATUS_FAILED);
        $details->addRefund('R-2', 'request-2', 1500, RefundStatus::STATUS_CANCELLED);
        $details->save();

        $read = PaymentDetails::of($payment);
        self::assertTrue($read->hasRefund('R-1'));
        self::assertFalse($read->hasRefund('R-9'));
        self::assertSame(RefundStatus::STATUS_CANCELLED, $read->getRefundStatus('R-2'));
        self::assertNull($read->getRefundStatus('R-9'));
        self::assertFalse($read->hasActiveRefund());

        $read->addRefund('R-3', 'request-3', 1500, RefundStatus::STATUS_PENDING);
        self::assertTrue($read->hasActiveRefund());
        self::assertSame([
            'R-1' => ['request_id' => 'request-1', 'amount' => 1500, 'status' => 'FAILED'],
            'R-2' => ['request_id' => 'request-2', 'amount' => 1500, 'status' => 'CANCELLED'],
            'R-3' => ['request_id' => 'request-3', 'amount' => 1500, 'status' => 'PENDING'],
        ], $read->refunds());
    }

    public function test_refund_status_is_recorded_only_for_a_known_refund_that_is_not_final(): void
    {
        $payment = new Payment();
        $details = PaymentDetails::of($payment);
        $details->addRefund('R-1', 'request-1', 1500, RefundStatus::STATUS_NEW);
        $details->addRefund('R-2', 'request-2', 1500, RefundStatus::STATUS_SUCCESSFUL);

        self::assertFalse($details->recordRefundStatus('R-9', RefundStatus::STATUS_SUCCESSFUL));
        self::assertFalse($details->recordRefundStatus('R-1', RefundStatus::STATUS_NEW));
        self::assertTrue($details->recordRefundStatus('R-1', RefundStatus::STATUS_PENDING));
        self::assertTrue($details->recordRefundStatus('R-1', RefundStatus::STATUS_CANCELLED));
        self::assertFalse($details->recordRefundStatus('R-1', RefundStatus::STATUS_SUCCESSFUL));
        self::assertFalse($details->recordRefundStatus('R-2', RefundStatus::STATUS_FAILED));
        $details->save();

        self::assertSame([
            'R-1' => ['request_id' => 'request-1', 'amount' => 1500, 'status' => 'CANCELLED'],
            'R-2' => ['request_id' => 'request-2', 'amount' => 1500, 'status' => 'SUCCESSFUL'],
        ], PaymentDetails::of($payment)->refunds());
    }

    public function test_corrupted_refunds_are_skipped(): void
    {
        $payment = new Payment();
        $payment->setDetails([PaynowGateway::DETAILS_KEY => ['refunds' => [
            'R-1' => 'x',
            'R-2' => ['request_id' => 5, 'amount' => 1500, 'status' => 'PENDING'],
            'R-3' => ['request_id' => 'request-3', 'amount' => '1500', 'status' => 'PENDING'],
            'R-4' => ['request_id' => 'request-4', 'amount' => 1500, 'status' => null],
            'R-5' => ['request_id' => 'request-5', 'amount' => 1500, 'status' => 'FAILED'],
        ]]]);
        $details = PaymentDetails::of($payment);

        self::assertSame(['R-5' => ['request_id' => 'request-5', 'amount' => 1500, 'status' => 'FAILED']], $details->refunds());
        self::assertFalse($details->hasRefund('R-2'));
        self::assertNull($details->getRefundStatus('R-4'));
        self::assertFalse($details->hasActiveRefund());

        $payment->setDetails([PaynowGateway::DETAILS_KEY => ['refunds' => 'x']]);
        self::assertSame([], PaymentDetails::of($payment)->refunds());
    }

    public function test_corrupted_details_are_read_as_empty(): void
    {
        $payment = new Payment();
        $payment->setDetails([PaynowGateway::DETAILS_KEY => [
            'payments' => ['P-1' => 'x', 'P-2' => ['external_id' => 5, 'amount' => '1500', 'currency' => 1, 'status' => false]],
            'current_payment_id' => 5,
            'completed_payment_id' => 5,
            'warnings' => ['x', ['type' => 5, 'payment_id' => 'P-1'], ['type' => 'duplicate_payment', 'payment_id' => 5], ['type' => 'duplicate_payment', 'payment_id' => 'P-1']],
        ]]);
        $details = PaymentDetails::of($payment);

        self::assertFalse($details->hasPayment('P-1'));
        self::assertTrue($details->hasPayment('P-2'));
        self::assertNull($details->getExternalId('P-2'));
        self::assertNull($details->getAmount('P-2'));
        self::assertNull($details->getCurrency('P-2'));
        self::assertNull($details->getStatus('P-2'));
        self::assertNull($details->getCurrentPaymentId());
        self::assertNull($details->getCompletedPaymentId());
        self::assertSame(['P-2'], $details->getOpenPaymentIds());
        self::assertSame([['type' => 'duplicate_payment', 'payment_id' => 'P-1']], $details->warnings());

        $payment->setDetails([PaynowGateway::DETAILS_KEY => ['payments' => [123 => ['status' => 'NEW']]]]);
        self::assertSame(['123'], PaymentDetails::of($payment)->getOpenPaymentIds());

        $payment->setDetails([PaynowGateway::DETAILS_KEY => ['warnings' => 'x']]);
        self::assertSame([], PaymentDetails::of($payment)->warnings());

        foreach (['x', ['payments' => 'x']] as $corrupted) {
            $payment->setDetails([PaynowGateway::DETAILS_KEY => $corrupted]);
            self::assertFalse(PaymentDetails::of($payment)->hasPayment('P-1'));
        }
    }
}
