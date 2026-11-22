<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Order;

use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Order\PaymentValidator;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Sylius\Component\Core\Model\Payment;

final class PaymentValidatorTest extends TestCase
{
    public function test_matching_payment_has_no_errors(): void
    {
        self::assertSame([], (new PaymentValidator())->validate(self::confirmed('P-1'), self::payment(), 'order-1-3f2504e04f89'));
        self::assertSame([], (new PaymentValidator())->validate(self::confirmed('P-1'), self::payment()));
    }

    public function test_payment_not_linked_to_the_sylius_payment_is_reported(): void
    {
        self::assertSame(
            ['Paynow payment is not linked to this payment', 'amount does not match', 'currency does not match'],
            (new PaymentValidator())->validate(self::confirmed('P-2'), self::payment()),
        );
    }

    public function test_changed_amount_is_reported(): void
    {
        $payment = self::payment();
        $payment->setAmount(1501);

        self::assertSame(['amount does not match'], (new PaymentValidator())->validate(self::confirmed('P-1'), $payment));
    }

    public function test_changed_currency_is_reported(): void
    {
        $payment = self::payment();
        $payment->setCurrencyCode('EUR');

        self::assertSame(['currency does not match'], (new PaymentValidator())->validate(self::confirmed('P-1'), $payment));
    }

    public function test_payment_without_saved_amount_or_currency_never_matches(): void
    {
        $payment = new Payment();
        $payment->setDetails([PaynowGateway::DETAILS_KEY => ['payments' => ['P-1' => ['external_id' => 'order-1-3f2504e04f89', 'status' => 'NEW']]]]);

        self::assertSame(['amount does not match', 'currency does not match'], (new PaymentValidator())->validate(self::confirmed('P-1'), $payment));
    }

    public function test_external_id_must_match_the_notified_one(): void
    {
        self::assertSame(['externalId does not match'], (new PaymentValidator())->validate(self::confirmed('P-1'), self::payment(), 'order-1-000000000000'));
    }

    private static function confirmed(string $paymentId): PaymentStatus
    {
        return new PaymentStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
    }

    private static function payment(): Payment
    {
        $payment = new Payment();
        $payment->setAmount(1500);
        $payment->setCurrencyCode('PLN');
        $details = PaymentDetails::of($payment);
        $details->addPayment('P-1', 'order-1-3f2504e04f89', 1500, 'PLN', PaymentStatus::STATUS_NEW);
        $details->save();

        return $payment;
    }
}
