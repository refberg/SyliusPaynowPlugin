<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Integration;

use Doctrine\Persistence\ObjectRepository;
use Sylius\Component\Payment\Model\PaymentRequestInterface;

final class ShopPaymentFlowTest extends IntegrationTestCase
{
    public function test_customer_is_redirected_to_paynow_with_server_side_amount(): void
    {
        $payment = $this->createPlacedOrder();

        $redirect = $this->payInShop();

        [$paymentId] = $this->paynow->paymentIds();
        self::assertSame('https://paywall.sandbox.paynow.pl/' . $paymentId . '?token=fake', $redirect);
        $request = $this->paynow->payment($paymentId)['request'];
        self::assertSame(1500, $request['amount']);
        self::assertSame('PLN', $request['currency']);
        self::assertSame(['email' => 'buyer@example.com'], $request['buyer']);
        self::assertIsString($request['continueUrl']);
        self::assertMatchesRegularExpression('#^http://localhost/en_US/order/after-pay/[0-9a-f-]{36}$#', $request['continueUrl']);
        $syliusPaymentId = $payment->getId();
        self::assertIsInt($syliusPaymentId);
        self::assertIsString($request['externalId']);
        self::assertMatchesRegularExpression('#^000000001-' . $syliusPaymentId . '-[0-9a-f]{12}$#', $request['externalId']);

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertSame($paymentId, $this->details($payment)->getCurrentPaymentId());
    }

    public function test_opening_the_pay_page_again_reuses_the_paynow_payment(): void
    {
        $this->createPlacedOrder();

        $first = $this->payInShop();
        $second = $this->payInShop();

        self::assertSame($first, $second);
        self::assertCount(1, $this->paynow->paymentIds());
    }

    public function test_paynow_error_does_not_send_the_customer_to_paynow(): void
    {
        $payment = $this->createPlacedOrder();
        $this->paynow->failNextRequest(500);

        $this->client->request('GET', '/en_US/order/order-token/pay');
        $response = $this->client->getResponse();
        if ($response->isRedirect()) {
            $this->client->request('GET', (string) $response->headers->get('Location'));
            $response = $this->client->getResponse();
        }

        self::assertStringNotContainsString('paynow.pl', (string) $response->headers->get('Location'));
        self::assertSame([], $this->paynow->paymentIds());
        self::assertSame('new', $this->reloadPayment($payment)->getState());

        $repository = self::service(ObjectRepository::class, 'sylius.repository.payment_request');
        $captures = $repository->findBy(['action' => PaymentRequestInterface::ACTION_CAPTURE]);
        self::assertCount(1, $captures);
        self::assertInstanceOf(PaymentRequestInterface::class, $captures[0]);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $captures[0]->getState());
    }
}
