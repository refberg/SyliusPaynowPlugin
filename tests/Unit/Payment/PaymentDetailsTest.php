<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Payment;

use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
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

    public function test_corrupted_details_are_read_as_empty(): void
    {
        $payment = new Payment();
        $payment->setDetails([PaynowGateway::DETAILS_KEY => [
            'payments' => ['P-1' => 'x', 'P-2' => ['external_id' => 5, 'amount' => '1500', 'currency' => 1, 'status' => false]],
            'current_payment_id' => 5,
        ]]);
        $details = PaymentDetails::of($payment);

        self::assertFalse($details->hasPayment('P-1'));
        self::assertTrue($details->hasPayment('P-2'));
        self::assertNull($details->getExternalId('P-2'));
        self::assertNull($details->getAmount('P-2'));
        self::assertNull($details->getCurrency('P-2'));
        self::assertNull($details->getStatus('P-2'));
        self::assertNull($details->getCurrentPaymentId());

        foreach (['x', ['payments' => 'x']] as $corrupted) {
            $payment->setDetails([PaynowGateway::DETAILS_KEY => $corrupted]);
            self::assertFalse(PaymentDetails::of($payment)->hasPayment('P-1'));
        }
    }
}
