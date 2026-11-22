<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Order;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\PaynowClient;
use Refberg\SyliusPaynowPlugin\Config\Environment;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Order\PaymentRequestBodyFactory;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
use Sylius\Bundle\CoreBundle\OrderPay\Provider\UrlProviderInterface;
use Sylius\Component\Core\Model\Address;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Order\Model\OrderInterface as BaseOrderInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Symfony\Component\HttpClient\MockHttpClient;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use function str_repeat;

final class PaymentRequestBodyFactoryTest extends TestCase
{
    public function test_body_is_built_from_the_sylius_payment(): void
    {
        [$request, $payment] = self::payment();

        $body = self::factory()->create($request, $payment, 'order-1-3f2504e04f89');

        self::assertSame([
            'amount' => 1500,
            'currency' => 'PLN',
            'externalId' => 'order-1-3f2504e04f89',
            'description' => 'Order 000000001',
            'continueUrl' => 'https://shop.example/after-pay',
            'buyer' => [
                'email' => 'buyer@example.com',
                'firstName' => 'Jan',
                'lastName' => 'Kowalski',
            ],
        ], $body);
    }

    public function test_body_is_accepted_by_the_paynow_client(): void
    {
        [$request, $payment] = self::payment();
        $paynow = new FakePaynow();
        $client = new PaynowClient(new MockHttpClient($paynow, 'https://' . FakePaynow::HOST), new SignatureVerifier());

        $created = $client->createPayment(
            new PaynowCredentials(FakePaynow::API_KEY, FakePaynow::SIGNATURE_KEY, Environment::Sandbox),
            self::factory()->create($request, $payment, 'order-1-3f2504e04f89'),
            'order-1-3f2504e04f89',
        );

        self::assertSame([$created->paymentId], $paynow->paymentIds());
    }

    public function test_continue_url_from_the_payload_replaces_the_after_pay_url(): void
    {
        [$request, $payment] = self::payment();
        $request->setPayload(['continue_url' => 'https://app.example/return']);

        self::assertSame('https://app.example/return', self::factory()->create($request, $payment, 'order-1-3f2504e04f89')['continueUrl']);
    }

    #[TestWith(['javascript:alert(1)'])]
    #[TestWith(['/relative'])]
    #[TestWith(['ftp://shop.example/'])]
    #[TestWith([['https://app.example/return']])]
    #[TestWith(['https://app.example/re turn'])]
    #[TestWith(["http://app.example/return\n"])]
    public function test_continue_url_must_be_an_absolute_http_url(mixed $url): void
    {
        [$request, $payment] = self::payment();
        $request->setPayload(['continue_url' => $url]);

        $this->expectExceptionMessage('Payload "continue_url" must be an absolute http(s) URL.');

        self::factory()->create($request, $payment, 'order-1-3f2504e04f89');
    }

    public function test_continue_url_of_1000_characters_is_accepted_and_longer_is_rejected(): void
    {
        [$request, $payment] = self::payment();
        $url = 'https://app.example/' . str_repeat('a', 980);
        $request->setPayload(['continue_url' => $url]);

        self::assertSame($url, self::factory()->create($request, $payment, 'order-1-3f2504e04f89')['continueUrl']);

        $request->setPayload(['continue_url' => $url . 'a']);
        $this->expectExceptionMessage('"continueUrl" must be at most 1000 characters long');

        self::factory()->create($request, $payment, 'order-1-3f2504e04f89');
    }

    public function test_too_long_after_pay_url_is_rejected(): void
    {
        [$request, $payment] = self::payment();

        $this->expectExceptionMessage('"continueUrl" must be at most 1000 characters long');

        self::factory('https://shop.example/' . str_repeat('a', 980))->create($request, $payment, 'order-1-3f2504e04f89');
    }

    public function test_without_the_shop_the_continue_url_is_required(): void
    {
        [$request, $payment] = self::payment();

        $this->expectExceptionMessage('Payload "continue_url" is required when the shop is not installed.');

        (new PaymentRequestBodyFactory(null))->create($request, $payment, 'order-1-3f2504e04f89');
    }

    public function test_without_the_shop_the_continue_url_from_the_payload_is_used(): void
    {
        [$request, $payment] = self::payment();
        $request->setPayload(['continue_url' => 'https://app.example/return']);

        self::assertSame('https://app.example/return', (new PaymentRequestBodyFactory(null))->create($request, $payment, 'order-1-3f2504e04f89')['continueUrl']);
    }

    #[TestWith([100])]
    #[TestWith([100000000])]
    public function test_amounts_within_the_paynow_limits_are_accepted(int $amount): void
    {
        [$request, $payment] = self::payment();
        $payment->setAmount($amount);

        self::assertSame($amount, self::factory()->create($request, $payment, 'order-1-3f2504e04f89')['amount']);
    }

    #[TestWith([99])]
    #[TestWith([100000001])]
    public function test_amounts_outside_the_paynow_limits_are_rejected(int $amount): void
    {
        [$request, $payment] = self::payment();
        $payment->setAmount($amount);

        $this->expectExceptionMessage('Paynow accepts amounts from 100 to 100000000.');

        self::factory()->create($request, $payment, 'order-1-3f2504e04f89');
    }

    public function test_payment_without_amount_is_rejected(): void
    {
        [$request, $payment] = self::payment();
        $unpriced = new Payment();
        $unpriced->setOrder($payment->getOrder());

        $this->expectExceptionMessage('Paynow accepts amounts from 100 to 100000000.');

        self::factory()->create($request, $unpriced, 'order-1-3f2504e04f89');
    }

    #[TestWith(['PLN'])]
    #[TestWith(['EUR'])]
    #[TestWith(['USD'])]
    #[TestWith(['GBP'])]
    public function test_paynow_currencies_are_accepted(string $currency): void
    {
        [$request, $payment] = self::payment();
        $payment->setCurrencyCode($currency);

        self::assertSame($currency, self::factory()->create($request, $payment, 'order-1-3f2504e04f89')['currency']);
    }

    #[TestWith(['CHF'])]
    #[TestWith(['pln'])]
    public function test_other_currencies_are_rejected(string $currency): void
    {
        [$request, $payment] = self::payment();
        $payment->setCurrencyCode($currency);

        $this->expectExceptionMessage('Paynow accepts only PLN, EUR, USD and GBP.');

        self::factory()->create($request, $payment, 'order-1-3f2504e04f89');
    }

    #[TestWith([''])]
    #[TestWith(['not-an-email'])]
    public function test_valid_customer_email_is_required(string $email): void
    {
        [$request, $payment] = self::payment();
        $payment->getOrder()?->getCustomer()?->setEmail($email);

        $this->expectExceptionMessage('Paynow requires a valid customer email address (at most 50 characters).');

        self::factory()->create($request, $payment, 'order-1-3f2504e04f89');
    }

    public function test_customer_email_of_50_characters_is_accepted_and_longer_is_rejected(): void
    {
        [$request, $payment] = self::payment();
        $customer = $payment->getOrder()?->getCustomer();
        self::assertInstanceOf(Customer::class, $customer);
        $customer->setEmail(str_repeat('a', 38) . '@example.com');

        self::assertSame(['email' => str_repeat('a', 38) . '@example.com', 'firstName' => 'Jan', 'lastName' => 'Kowalski'], self::factory()->create($request, $payment, 'order-1-3f2504e04f89')['buyer']);

        $customer->setEmail(str_repeat('a', 39) . '@example.com');
        $this->expectException(InvalidArgumentException::class);

        self::factory()->create($request, $payment, 'order-1-3f2504e04f89');
    }

    public function test_order_without_customer_is_rejected(): void
    {
        [$request, $payment] = self::payment();
        $payment->getOrder()?->setCustomer(null);

        $this->expectException(InvalidArgumentException::class);

        self::factory()->create($request, $payment, 'order-1-3f2504e04f89');
    }

    public function test_external_id_must_have_1_to_100_characters(): void
    {
        [$request, $payment] = self::payment();

        self::assertSame(str_repeat('a', 100), self::factory()->create($request, $payment, str_repeat('a', 100))['externalId']);

        foreach (['', str_repeat('a', 101)] as $externalId) {
            try {
                self::factory()->create($request, $payment, $externalId);
                self::fail('Expected an exception.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Paynow "externalId" must have 1 to 100 characters.', $exception->getMessage());
            }
        }
    }

    public function test_payment_without_order_is_rejected(): void
    {
        [$request] = self::payment();
        $payment = new class() extends Payment {
            public function getOrder(): ?BaseOrderInterface
            {
                return null;
            }
        };
        $payment->setAmount(1500);
        $payment->setCurrencyCode('PLN');

        $this->expectExceptionMessage('Payment has no order.');

        self::factory()->create($request, $payment, 'order-1-3f2504e04f89');
    }

    public function test_long_description_and_buyer_names_are_cut_to_the_paynow_limits(): void
    {
        [$request, $payment] = self::payment();
        $order = $payment->getOrder();
        self::assertInstanceOf(Order::class, $order);
        $order->setNumber(str_repeat('Ż', 300));
        $address = $order->getBillingAddress();
        self::assertInstanceOf(Address::class, $address);
        $address->setFirstName(' ' . str_repeat('Ą', 60));
        $address->setLastName(' ' . str_repeat('B', 60));

        $body = self::factory()->create($request, $payment, 'order-1-3f2504e04f89');

        self::assertSame('Order ' . str_repeat('Ż', 249), $body['description']);
        self::assertSame(['email' => 'buyer@example.com', 'firstName' => str_repeat('Ą', 50), 'lastName' => str_repeat('B', 50)], $body['buyer']);
    }

    public function test_buyer_has_only_the_email_without_a_billing_address_or_names(): void
    {
        [$request, $payment] = self::payment();
        $order = $payment->getOrder();
        self::assertInstanceOf(Order::class, $order);

        $order->setBillingAddress(new Address());
        self::assertSame(['email' => 'buyer@example.com'], self::factory()->create($request, $payment, 'order-1-3f2504e04f89')['buyer']);

        $order->setBillingAddress(null);
        self::assertSame(['email' => 'buyer@example.com'], self::factory()->create($request, $payment, 'order-1-3f2504e04f89')['buyer']);
    }

    private static function factory(string $afterPayUrl = 'https://shop.example/after-pay'): PaymentRequestBodyFactory
    {
        $afterPay = self::createStub(UrlProviderInterface::class);
        $afterPay->method('getUrl')->willReturn($afterPayUrl);

        return new PaymentRequestBodyFactory($afterPay);
    }

    /**
     * @return array{PaymentRequest, Payment}
     */
    private static function payment(): array
    {
        $customer = new Customer();
        $customer->setEmail('buyer@example.com');

        $address = new Address();
        $address->setFirstName('Jan');
        $address->setLastName('Kowalski');

        $order = new Order();
        $order->setNumber('000000001');
        $order->setCustomer($customer);
        $order->setBillingAddress($address);

        $payment = new Payment();
        $payment->setAmount(1500);
        $payment->setCurrencyCode('PLN');
        $payment->setOrder($order);

        $method = new PaymentMethod();
        $method->setCode('PAYNOW');

        return [new PaymentRequest($payment, $method), $payment];
    }
}
