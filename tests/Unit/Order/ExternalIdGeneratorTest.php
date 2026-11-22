<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Order;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Order\ExternalIdGenerator;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentRequest;
use function str_repeat;
use function strlen;

final class ExternalIdGeneratorTest extends TestCase
{
    public function test_external_id_contains_the_order_number_the_payment_id_and_the_request_hash(): void
    {
        $externalId = (new ExternalIdGenerator())->generate(self::payment(42, 'SO/2026/001'), self::request('3F2504E0-4F89-11D3-9A0C-0305E82C3301'));

        self::assertSame('SO2026001-42-3f2504e04f89', $externalId);
        self::assertSame(42, (new ExternalIdGenerator())->extractPaymentId($externalId));
    }

    public function test_long_or_empty_order_numbers_keep_the_external_id_short(): void
    {
        $generator = new ExternalIdGenerator();

        $long = $generator->generate(self::payment(7, str_repeat('9', 120)), self::request('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));
        self::assertSame(40 + strlen('-7-3f2504e04f89'), strlen($long));
        self::assertSame(7, $generator->extractPaymentId($long));

        self::assertSame('order-7-3f2504e04f89', $generator->generate(self::payment(7, '///'), self::request('3f2504e0-4f89-11d3-9a0c-0305e82c3301')));
    }

    public function test_external_id_fits_the_paynow_limit_for_the_largest_payment_id(): void
    {
        $externalId = (new ExternalIdGenerator())->generate(self::payment(999999999999999999, str_repeat('9', 120)), self::request('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        self::assertLessThanOrEqual(100, strlen($externalId));
        self::assertSame(999999999999999999, (new ExternalIdGenerator())->extractPaymentId($externalId));
    }

    #[TestWith(['order-1'])]
    #[TestWith(['order-x-3f2504e04f89'])]
    #[TestWith(['order-1-3F2504E04F89'])]
    #[TestWith(['order-1-3f2504e04f89-suffix'])]
    #[TestWith(['order-1234567890123456789-3f2504e04f89'])]
    #[TestWith(["order-1-3f2504e04f89\n"])]
    public function test_foreign_external_ids_have_no_payment_id(string $externalId): void
    {
        self::assertNull((new ExternalIdGenerator())->extractPaymentId($externalId));
    }

    public function test_unsaved_payment_or_payment_request_cannot_get_an_external_id(): void
    {
        $unsavedPayment = new Payment();
        $unsavedPayment->setOrder(new Order());
        $unsavedRequest = new PaymentRequest(new Payment(), new PaymentMethod());

        foreach ([[$unsavedPayment, self::request('3f2504e0-4f89-11d3-9a0c-0305e82c3301')], [self::payment(7, 'SO1'), $unsavedRequest]] as [$payment, $request]) {
            try {
                (new ExternalIdGenerator())->generate($payment, $request);
                self::fail('Expected an exception.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Payment and payment request must be persisted before creating a Paynow payment.', $exception->getMessage());
            }
        }
    }

    public function test_numeric_string_payment_id_is_accepted(): void
    {
        $externalId = (new ExternalIdGenerator())->generate(self::payment('42', 'SO1'), self::request('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));

        self::assertSame('SO1-42-3f2504e04f89', $externalId);
    }

    #[TestWith(['abc'])]
    #[TestWith(['42x'])]
    #[TestWith(["42\n"])]
    #[TestWith(['-42'])]
    #[TestWith(['1234567890123456789'])]
    #[TestWith([4.2])]
    #[TestWith([true])]
    #[TestWith([0])]
    #[TestWith([-42])]
    #[TestWith([1000000000000000000])]
    public function test_payment_id_other_than_a_positive_integer_of_up_to_18_digits_is_rejected(int|string|float|bool $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Paynow payments need a numeric payment ID.');

        (new ExternalIdGenerator())->generate(self::payment($id, 'SO1'), self::request('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));
    }

    private static function payment(int|string|float|bool $id, string $number): Payment
    {
        $payment = new class($id) extends Payment {
            public function __construct(private readonly int|string|float|bool $fixedId)
            {
                parent::__construct();
            }

            public function getId(): int|string|float|bool
            {
                return $this->fixedId;
            }
        };
        $order = new Order();
        $order->setNumber($number);
        $payment->setOrder($order);

        return $payment;
    }

    private static function request(string $hash): PaymentRequest
    {
        return new class($hash) extends PaymentRequest {
            public function __construct(private readonly string $fixedHash)
            {
                parent::__construct(new Payment(), new PaymentMethod());
            }

            public function getId(): string
            {
                return $this->fixedHash;
            }
        };
    }
}
