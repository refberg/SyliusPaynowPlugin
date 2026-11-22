<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Integration;

use Doctrine\Persistence\ObjectRepository;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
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

    public function test_returning_from_paynow_does_not_pay_the_order_by_itself(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();

        // The return URL can be opened by anyone: it is not proof of payment.
        self::assertTrue($this->returnFromPaynow($paymentId)->isRedirect());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertCount(1, $this->paynow->requests('GET'));
        $captures = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE);
        self::assertCount(1, $captures);
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $captures[0]->getState());
    }

    public function test_returning_after_the_customer_paid_completes_the_payment_from_the_paynow_status(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        self::assertStringContainsString('/order/thank-you', (string) $this->returnFromPaynow($paymentId)->headers->get('Location'));

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame('paid', $payment->getOrder()?->getPaymentState());
        $captures = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE);
        self::assertCount(1, $captures);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $captures[0]->getState());
        self::assertSame($paymentId, $captures[0]->getResponseData()['payment_id'] ?? null);

        self::assertTrue($this->returnFromPaynow($paymentId)->isRedirect());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertCount(1, $this->paynow->requests('GET'));
        self::assertSame($paymentId, $this->details($payment)->getCompletedPaymentId());
    }

    public function test_returning_after_a_rejected_payment_lets_the_customer_pay_again(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$firstPaymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($firstPaymentId, PaymentStatus::STATUS_REJECTED);

        self::assertTrue($this->returnFromPaynow($firstPaymentId)->isRedirect());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        $captures = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE);
        self::assertCount(1, $captures);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $captures[0]->getState());

        $this->payInShop();

        self::assertCount(2, $this->paynow->paymentIds());
        self::assertNotSame($firstPaymentId, $this->details($payment)->getCurrentPaymentId());
    }

    public function test_confirmed_paynow_payment_does_not_complete_a_payment_whose_amount_changed(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $changed = $this->reloadPayment($payment);
        $changed->setAmount(1600);
        $this->em()->flush();

        self::assertTrue($this->returnFromPaynow($paymentId)->isRedirect());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_paynow_error_while_reading_the_status_fails_only_the_status_request(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->paynow->failNextRequest(500);

        self::assertTrue($this->returnFromPaynow($paymentId)->isRedirect());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        $statuses = $this->paymentRequests(PaymentRequestInterface::ACTION_STATUS);
        self::assertCount(1, $statuses);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statuses[0]->getState());
        $captures = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE);
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $captures[0]->getState());
    }
}
