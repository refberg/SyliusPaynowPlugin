<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Integration;

use Doctrine\Persistence\ObjectRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Payment\PaymentDetails;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use function array_filter;
use function json_encode;
use function sprintf;
use function str_contains;
use function substr;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;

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
        self::assertSame(self::METHOD_CODE, $this->details($payment)->getMethodCode($paymentId));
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
        $expires = $this->paynow->requests('PATCH');
        self::assertCount(1, $expires);
        self::assertSame('/v3/payments/' . $firstPaymentId . '/expire', $expires[0]['path']);
    }

    #[TestWith([PaymentStatus::STATUS_REJECTED, 'notification'])]
    #[TestWith([PaymentStatus::STATUS_REJECTED, 'return'])]
    #[TestWith([PaymentStatus::STATUS_ERROR, 'notification'])]
    #[TestWith([PaymentStatus::STATUS_ERROR, 'return'])]
    public function test_rejected_paynow_payment_is_expired_in_paynow_so_the_customer_pays_again_from_the_shop(string $status, string $checkedBy): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, $status);

        if ('notification' === $checkedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId, $status)->getStatusCode());
        } else {
            self::assertTrue($this->returnFromPaynow($paymentId)->isRedirect());
        }

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0]->getState());
        $expires = $this->paynow->requests('PATCH');
        self::assertCount(1, $expires);
        self::assertSame('/v3/payments/' . $paymentId . '/expire', $expires[0]['path']);
        self::assertSame('{"expireRecoveredPayments":true}', $expires[0]['body']);
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $this->paynow->payment($paymentId)['status']);
        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertSame($status, $this->details($payment)->getStatus($paymentId));
    }

    public function test_duplicated_rejected_notification_expires_the_paynow_payment_once(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_REJECTED);
        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId, PaymentStatus::STATUS_REJECTED)->getStatusCode());

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId, PaymentStatus::STATUS_REJECTED)->getStatusCode());

        self::assertCount(1, $this->paynow->requests('PATCH'));
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $this->details($payment)->getStatus($paymentId));
        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_paynow_error_while_expiring_a_rejected_payment_does_not_block_the_notification(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_REJECTED);
        $this->paynow->failNextRequest(503, pathPattern: '#/expire$#');

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId, PaymentStatus::STATUS_REJECTED)->getStatusCode());

        self::assertCount(1, $this->paynow->requests('PATCH'));
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY)[0]->getState());
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0]->getState());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertSame(PaymentStatus::STATUS_REJECTED, $this->paynow->payment($paymentId)['status']);
    }

    public function test_expired_paynow_payment_fails_the_capture_without_expiring_it_again(): void
    {
        $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_EXPIRED);

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId, PaymentStatus::STATUS_EXPIRED)->getStatusCode());

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0]->getState());
        self::assertCount(0, $this->paynow->requests('PATCH'));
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

    public function test_signed_notification_pays_the_order_without_the_customer_returning(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        $response = $this->notifyPayment($paymentId);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame('paid', $payment->getOrder()?->getPaymentState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0]->getState());
        $notifies = $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY);
        self::assertCount(1, $notifies);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifies[0]->getState());
    }

    public function test_duplicated_notifications_pay_the_order_once(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());
        $details = $this->reloadPayment($payment)->getDetails();

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame($details, $payment->getDetails());
        self::assertSame('paid', $payment->getOrder()?->getPaymentState());
        self::assertCount(1, $payment->getOrder()->getPayments());
        self::assertSame($paymentId, $this->details($payment)->getCompletedPaymentId());
    }

    public function test_late_pending_notification_does_not_undo_the_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->notifyPayment($paymentId);

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId, PaymentStatus::STATUS_PENDING)->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_notification_status_is_ignored_in_favour_of_the_paynow_api(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_PENDING);

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    /**
     * @return iterable<string, array{0: callable(string, string): array{0: string, 1: ?string}}>
     */
    public static function invalidNotifications(): iterable
    {
        yield 'wrong signature' => [static fn (string $body, string $signature): array => [$body, self::signNotification($body . ' ')]];
        yield 'missing signature' => [static fn (string $body, string $signature): array => [$body, null]];
        yield 'body changed after signing' => [static fn (string $body, string $signature): array => [substr($body, 0, -3) . 'X"}', $signature]];
        yield 'not json' => [static fn (string $body, string $signature): array => ['not json', self::signNotification('not json')]];
    }

    /**
     * @param callable(string, string): array{0: string, 1: ?string} $tamper
     */
    #[DataProvider('invalidNotifications')]
    public function test_invalid_notification_is_rejected_before_anything_is_stored(callable $tamper): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $body = self::notificationBody($paymentId, $this->externalId($paymentId), PaymentStatus::STATUS_CONFIRMED);
        [$sentBody, $signature] = $tamper($body, self::signNotification($body));

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($sentBody, $signature)->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertCount(0, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
        self::assertCount(0, $this->paynow->requests('GET'));
    }

    public function test_notification_body_reaches_the_handler_byte_for_byte(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $body = json_encode([
            'paymentId' => $paymentId,
            'externalId' => $this->paynow->payment($paymentId)['request']['externalId'] ?? null,
            'status' => PaymentStatus::STATUS_CONFIRMED,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $this->notify($body, self::signNotification($body))->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_signed_notification_for_an_unknown_payment_returns_404(): void
    {
        $this->createPlacedOrder();
        $body = self::notificationBody('UNKNOWN-1', '000000001-999999-abcdefabcdef', PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->notify($body, self::signNotification($body))->getStatusCode());

        self::assertCount(0, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
    }

    public function test_signed_notification_with_an_external_id_the_plugin_did_not_generate_returns_404(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $body = self::notificationBody($paymentId, 'order-000000001', PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->notify($body, self::signNotification($body))->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertCount(0, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
        self::assertCount(0, $this->paynow->requests('GET'));
    }

    public function test_notification_with_a_paynow_payment_not_linked_to_the_payment_fails_the_notify_request(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $body = self::notificationBody('OTHER-PAYMENT', $this->externalId($paymentId), PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(Response::HTTP_OK, $this->notify($body, self::signNotification($body))->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        $notifies = $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY);
        self::assertCount(1, $notifies);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $notifies[0]->getState());
        self::assertCount(0, $this->paynow->requests('GET'));
    }

    #[TestWith([503, 'SYSTEM_TEMPORARILY_UNAVAILABLE'])]
    #[TestWith([404, 'NOT_FOUND'])]
    public function test_paynow_error_while_handling_a_notification_lets_paynow_retry(int $httpStatus, string $errorType): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->paynow->failNextRequest($httpStatus, $errorType);

        self::assertGreaterThanOrEqual(500, $this->notifyPayment($paymentId)->getStatusCode());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
        $notifies = $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY);
        self::assertCount(1, $notifies);
        self::assertSame(PaymentRequestInterface::STATE_NEW, $notifies[0]->getState());

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame('paid', $payment->getOrder()?->getPaymentState());
        self::assertSame($paymentId, PaymentDetails::of($payment)->getCompletedPaymentId());
        $notifies = $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY);
        self::assertCount(2, $notifies);
        self::assertSame(PaymentRequestInterface::STATE_NEW, $notifies[0]->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notifies[1]->getState());
    }

    #[TestWith(['notification'])]
    #[TestWith(['return'])]
    public function test_payment_made_in_paynow_after_the_customer_switched_payment_method_completes_it_with_a_warning(string $confirmedBy): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createBankTransferMethod($payment));
        $this->em()->flush();

        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        if ('notification' === $confirmedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());
            self::assertTrue($this->returnFromPaynow($paymentId)->isRedirect());
        } else {
            self::assertTrue($this->returnFromPaynow($paymentId)->isRedirect());
            self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());
        }

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        $details = PaymentDetails::of($payment);
        self::assertSame($paymentId, $details->getCompletedPaymentId());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'payment_id' => $paymentId]], $details->warnings());
    }

    #[TestWith(['notification'])]
    #[TestWith(['return'])]
    public function test_pending_paynow_payment_after_the_customer_switched_payment_method_keeps_the_new_method(string $checkedBy): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createBankTransferMethod($payment));
        $this->em()->flush();
        self::assertCount(1, $this->paynow->requests('PATCH'));

        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_PENDING);
        if ('notification' === $checkedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId, PaymentStatus::STATUS_PENDING)->getStatusCode());
        } else {
            self::assertTrue($this->returnFromPaynow($paymentId)->isRedirect());
        }

        $payment = $this->reloadPayment($payment);
        self::assertSame('new', $payment->getState());
        self::assertSame('BANK_TRANSFER', $payment->getMethod()?->getCode());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
    }

    public function test_switching_payment_method_asks_paynow_to_expire_the_new_payment_without_recording_it(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createBankTransferMethod($payment));
        $this->em()->flush();

        $expires = $this->paynow->requests('PATCH');
        self::assertCount(1, $expires);
        self::assertSame('/v3/payments/' . $paymentId . '/expire', $expires[0]['path']);
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $this->paynow->payment($paymentId)['status']);
        self::assertSame(PaymentStatus::STATUS_NEW, $this->details($payment)->getStatus($paymentId));
        self::assertSame(PaymentRequestInterface::STATE_CANCELLED, $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0]->getState());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_paynow_error_while_expiring_the_payment_does_not_block_the_payment_method_switch(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $captureResponse = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0]->getResponseData();
        $this->paynow->failNextRequest(503, pathPattern: '#/expire$#');

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createBankTransferMethod($payment));
        $this->em()->flush();

        self::assertCount(1, $this->paynow->requests('PATCH'));
        $payment = $this->reloadPayment($payment);
        self::assertSame('BANK_TRANSFER', $payment->getMethod()?->getCode());
        self::assertSame('new', $payment->getState());
        self::assertSame(PaymentStatus::STATUS_NEW, PaymentDetails::of($payment)->getStatus($paymentId));
        $capture = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0];
        self::assertSame(PaymentRequestInterface::STATE_CANCELLED, $capture->getState());
        self::assertSame($captureResponse, $capture->getResponseData());
        self::assertSame(PaymentStatus::STATUS_NEW, $this->paynow->payment($paymentId)['status']);
    }

    public function test_switching_payment_method_expires_a_pending_paynow_payment_too(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_PENDING);
        self::assertTrue($this->returnFromPaynow($paymentId)->isRedirect());
        self::assertSame(PaymentStatus::STATUS_PENDING, $this->details($payment)->getStatus($paymentId));

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createBankTransferMethod($payment));
        $this->em()->flush();

        self::assertCount(1, $this->paynow->requests('PATCH'));
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $this->paynow->payment($paymentId)['status']);
        self::assertSame('BANK_TRANSFER', $this->reloadPayment($payment)->getMethod()?->getCode());
    }

    public function test_expired_paynow_payment_after_the_customer_switched_payment_method_keeps_the_payment_new(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createBankTransferMethod($payment));
        $this->em()->flush();

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId, PaymentStatus::STATUS_EXPIRED)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('new', $payment->getState());
        self::assertSame('BANK_TRANSFER', $payment->getMethod()?->getCode());
        self::assertSame(PaymentStatus::STATUS_EXPIRED, PaymentDetails::of($payment)->getStatus($paymentId));
    }

    public function test_payment_made_in_the_old_paynow_payment_after_switching_to_another_paynow_method_restores_the_paid_method(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createPaynowMethod('PAYNOW2'));
        $this->em()->flush();

        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        self::assertTrue($this->returnFromPaynow($paymentId)->isRedirect());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'payment_id' => $paymentId]], PaymentDetails::of($payment)->warnings());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_notification_at_the_url_of_another_method_of_the_same_paynow_shop_keeps_the_paid_method(bool $switchedAndBack): void
    {
        $payment = $this->createPlacedOrder();
        $paidMethod = $this->createPaynowMethod('PAYNOW2');
        $payment->setMethod($paidMethod);
        $this->em()->flush();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        if ($switchedAndBack) {
            $payment = $this->reloadPayment($payment);
            $payment->setMethod($this->createBankTransferMethod($payment));
            $this->em()->flush();
            $payment = $this->reloadPayment($payment);
            $payment->setMethod($this->em()->find($paidMethod::class, $paidMethod->getId()));
            $this->em()->flush();
        }
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame('PAYNOW2', $payment->getMethod()?->getCode());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
    }

    #[TestWith([self::METHOD_CODE])]
    #[TestWith(['BANK_TRANSFER'])]
    public function test_notification_at_the_url_of_another_method_restores_the_paid_method_after_the_customer_switched(string $switchedTo): void
    {
        $payment = $this->createPaymentSwitchedFromPaynow2($switchedTo);
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            self::assertSame(Response::HTTP_OK, $this->notifyPayment($paymentId)->getStatusCode());

            $payment = $this->reloadPayment($payment);
            self::assertSame('completed', $payment->getState());
            self::assertSame('PAYNOW2', $payment->getMethod()?->getCode());
            self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'payment_id' => $paymentId]], PaymentDetails::of($payment)->warnings());
            $notifies = $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY);
            self::assertCount($attempt, $notifies);
            foreach ($notifies as $notify) {
                self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $notify->getState());
            }
        }
    }

    #[TestWith([self::METHOD_CODE])]
    #[TestWith(['BANK_TRANSFER'])]
    public function test_status_requested_through_the_api_with_another_method_restores_the_paid_method(string $switchedTo): void
    {
        $payment = $this->createPaymentSwitchedFromPaynow2($switchedTo);
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        $created = $this->postPaymentRequest([
            'paymentId' => $payment->getId(),
            'paymentMethodCode' => self::METHOD_CODE,
            'action' => PaymentRequestInterface::ACTION_STATUS,
        ]);

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $created['state'] ?? null, (string) $this->client->getResponse()->getContent());
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame('PAYNOW2', $payment->getMethod()?->getCode());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'payment_id' => $paymentId]], PaymentDetails::of($payment)->warnings());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $this->paymentRequests(PaymentRequestInterface::ACTION_STATUS)[0]->getState());
    }

    #[TestWith([FakePaynow::API_KEY, FakePaynow::SIGNATURE_KEY])]
    #[TestWith([FakePaynow::OTHER_API_KEY, FakePaynow::OTHER_SIGNATURE_KEY])]
    public function test_returning_from_the_payment_of_another_paynow_method_checks_the_old_payment_with_the_method_that_created_it(string $apiKey, string $signatureKey): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$firstPaymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($firstPaymentId, PaymentStatus::STATUS_CONFIRMED);

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createPaynowMethod('PAYNOW2', $apiKey, $signatureKey));
        $this->em()->flush();
        $this->payInShop();
        [, $secondPaymentId] = $this->paynow->paymentIds();
        self::assertSame($apiKey, $this->paynow->payment($secondPaymentId)['apiKey']);

        self::assertTrue($this->returnFromPaynow($secondPaymentId)->isRedirect());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'payment_id' => $firstPaymentId]], PaymentDetails::of($payment)->warnings());
    }

    #[TestWith(['notification'])]
    #[TestWith(['return'])]
    #[TestWith(['api'])]
    public function test_other_open_paynow_payment_is_expired_when_the_old_one_pays_the_payment(string $confirmedBy): void
    {
        [$payment, $paidPaymentId, $otherPaymentId] = $this->createPaymentWithTwoPaynowPayments('PAYNOW2');
        $this->paynow->setStatus($paidPaymentId, PaymentStatus::STATUS_CONFIRMED);

        if ('notification' === $confirmedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyPayment($paidPaymentId)->getStatusCode());
        } elseif ('return' === $confirmedBy) {
            self::assertTrue($this->returnFromPaynow($paidPaymentId)->isRedirect());
        } else {
            $this->postPaymentRequest([
                'paymentId' => $payment->getId(),
                'paymentMethodCode' => self::METHOD_CODE,
                'action' => PaymentRequestInterface::ACTION_STATUS,
            ]);
            self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        }

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame($paidPaymentId, PaymentDetails::of($payment)->getCompletedPaymentId());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $this->paynow->payment($otherPaymentId)['status']);
        self::assertSame(PaymentStatus::STATUS_EXPIRED, PaymentDetails::of($payment)->getStatus($otherPaymentId));
    }

    public function test_return_from_paynow_completes_the_payment_paid_with_the_older_paynow_payment_when_reading_the_newer_one_fails(): void
    {
        [$payment, $paidPaymentId, $newerPaymentId] = $this->createPaymentWithTwoPaynowPayments(self::METHOD_CODE);
        $this->paynow->setStatus($paidPaymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->paynow->failNextRequest(503, pathPattern: sprintf('#/%s/status$#', $newerPaymentId));

        self::assertTrue($this->returnFromPaynow($newerPaymentId)->isRedirect());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        $details = $this->details($payment);
        self::assertSame($paidPaymentId, $details->getCompletedPaymentId());
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $details->getStatus($newerPaymentId));
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $this->paymentRequests(PaymentRequestInterface::ACTION_STATUS)[0]->getState());
    }

    public function test_other_open_paynow_payment_of_the_same_method_is_expired_when_the_old_one_pays_the_payment(): void
    {
        [$payment, $paidPaymentId, $otherPaymentId] = $this->createPaymentWithTwoPaynowPayments(self::METHOD_CODE);
        $this->paynow->setStatus($paidPaymentId, PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paidPaymentId)->getStatusCode());

        self::assertSame(PaymentStatus::STATUS_EXPIRED, $this->paynow->payment($otherPaymentId)['status']);
        $details = $this->details($payment);
        self::assertSame($paidPaymentId, $details->getCompletedPaymentId());
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $details->getStatus($otherPaymentId));
        self::assertSame([], $details->warnings());
    }

    #[TestWith([PaymentStatus::STATUS_REJECTED])]
    #[TestWith([PaymentStatus::STATUS_ERROR])]
    public function test_other_paynow_payment_that_may_be_retried_in_paynow_is_expired(string $status): void
    {
        [$payment, $paidPaymentId, $otherPaymentId] = $this->createPaymentWithTwoPaynowPayments('PAYNOW2');
        $this->paynow->setStatus($paidPaymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->paynow->setStatus($otherPaymentId, $status);

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paidPaymentId)->getStatusCode());

        self::assertCount(1, $this->expireRequests($otherPaymentId));
        $details = $this->details($payment);
        self::assertSame($paidPaymentId, $details->getCompletedPaymentId());
        self::assertSame(PaymentStatus::STATUS_EXPIRED, $details->getStatus($otherPaymentId));
    }

    public function test_other_paynow_payment_with_another_amount_does_not_block_the_paid_one(): void
    {
        [$payment, $paidPaymentId, $otherPaymentId] = $this->createPaymentWithTwoPaynowPayments(self::METHOD_CODE);
        $details = PaymentDetails::of($payment);
        $details->addPayment($otherPaymentId, $this->externalId($otherPaymentId), 999, 'PLN', PaymentStatus::STATUS_NEW, self::METHOD_CODE);
        $details->save();
        $this->em()->flush();
        $this->paynow->setStatus($paidPaymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->paynow->setStatus($otherPaymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->paynow->failNextRequest(409, 'CONFLICT', sprintf('#/%s/expire$#', $otherPaymentId));

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paidPaymentId)->getStatusCode());

        self::assertCount(1, $this->expireRequests($otherPaymentId));
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        $details = $this->details($payment);
        self::assertSame($paidPaymentId, $details->getCompletedPaymentId());
        self::assertSame([], $details->warnings());
    }

    public function test_other_paynow_payment_already_paid_is_recorded_as_a_duplicate_and_not_expired(): void
    {
        [$payment, $paidPaymentId, $otherPaymentId] = $this->createPaymentWithTwoPaynowPayments('PAYNOW2');
        $this->paynow->setStatus($paidPaymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->paynow->setStatus($otherPaymentId, PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paidPaymentId)->getStatusCode());

        self::assertSame([], $this->expireRequests($otherPaymentId));
        $details = $this->details($payment);
        self::assertSame($paidPaymentId, $details->getCompletedPaymentId());
        self::assertContains(['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'payment_id' => $otherPaymentId], $details->warnings());
    }

    #[TestWith([503, 'SYSTEM_TEMPORARILY_UNAVAILABLE', 'status', 0])]
    #[TestWith([409, 'CONFLICT', 'expire', 1])]
    public function test_paynow_error_for_the_other_open_payment_does_not_block_the_paid_one(int $httpStatus, string $errorType, string $endpoint, int $expireRequests): void
    {
        [$payment, $paidPaymentId, $otherPaymentId] = $this->createPaymentWithTwoPaynowPayments(self::METHOD_CODE);
        $this->paynow->setStatus($paidPaymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->paynow->failNextRequest($httpStatus, $errorType, sprintf('#/%s/%s$#', $otherPaymentId, $endpoint));

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paidPaymentId)->getStatusCode());

        self::assertCount($expireRequests, $this->expireRequests($otherPaymentId));
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY)[0]->getState());

        $this->paynow->setStatus($otherPaymentId, PaymentStatus::STATUS_CONFIRMED);
        self::assertSame(Response::HTTP_OK, $this->notifyPayment($otherPaymentId)->getStatusCode());

        $details = $this->details($payment);
        self::assertSame($paidPaymentId, $details->getCompletedPaymentId());
        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'payment_id' => $otherPaymentId]], $details->warnings());
    }

    public function test_other_open_payment_of_a_method_without_credentials_does_not_block_the_paid_one(): void
    {
        [$payment, $paidPaymentId, $otherPaymentId] = $this->createPaymentWithTwoPaynowPayments('PAYNOW2');
        $this->reloadPayment($payment)->getMethod()?->getGatewayConfig()?->setConfig([PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox']);
        $this->em()->flush();
        $this->paynow->setStatus($paidPaymentId, PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(Response::HTTP_OK, $this->notifyPayment($paidPaymentId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        self::assertSame([], array_filter($this->paynow->requests(), static fn (array $request): bool => str_contains($request['path'], $otherPaymentId)));
    }

    public function test_notification_for_a_method_without_credentials_returns_503_so_paynow_retries(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        [$paymentId] = $this->paynow->paymentIds();
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);
        $this->createPaynowMethod('PAYNOW_EMPTY')->getGatewayConfig()?->setConfig([PaynowGateway::CONFIG_ENVIRONMENT => 'sandbox']);
        $this->em()->flush();
        $body = self::notificationBody($paymentId, $this->externalId($paymentId), PaymentStatus::STATUS_CONFIRMED);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $this->notify($body, self::signNotification($body), 'PAYNOW_EMPTY')->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertCount(0, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
    }

    private function createPaymentSwitchedFromPaynow2(string $methodCode): PaymentInterface
    {
        $payment = $this->createPlacedOrder();
        $paynow = $payment->getMethod();
        self::assertNotNull($paynow);
        $payment->setMethod($this->createPaynowMethod('PAYNOW2'));
        $this->em()->flush();
        $this->payInShop();

        $payment = $this->reloadPayment($payment);
        $payment->setMethod(self::METHOD_CODE === $methodCode ? $this->em()->find($paynow::class, $paynow->getId()) : $this->createBankTransferMethod($payment));
        $this->em()->flush();

        return $this->reloadPayment($payment);
    }

    /**
     * The customer opens a Paynow payment, switches the payment method and opens another one with $secondMethodCode.
     *
     * @return array{PaymentInterface, string, string}
     */
    private function createPaymentWithTwoPaynowPayments(string $secondMethodCode): array
    {
        $payment = $this->createPlacedOrder();
        $paynow = $payment->getMethod();
        self::assertNotNull($paynow);
        $this->payInShop();

        $payment = $this->reloadPayment($payment);
        if (self::METHOD_CODE === $secondMethodCode) {
            $payment->setMethod($this->createBankTransferMethod($payment));
            $this->em()->flush();
            $payment = $this->reloadPayment($payment);
            $payment->setMethod($this->em()->find($paynow::class, $paynow->getId()));
        } else {
            $payment->setMethod($this->createPaynowMethod($secondMethodCode, FakePaynow::OTHER_API_KEY, FakePaynow::OTHER_SIGNATURE_KEY));
        }
        $this->em()->flush();
        $this->payInShop();
        [$firstPaymentId, $secondPaymentId] = $this->paynow->paymentIds();

        return [$this->reloadPayment($payment), $firstPaymentId, $secondPaymentId];
    }

    /**
     * @return array<int, array{method: string, path: string, body: string, headers: array<string, string>}>
     */
    private function expireRequests(string $paymentId): array
    {
        return array_filter($this->paynow->requests('PATCH'), static fn (array $request): bool => str_contains($request['path'], $paymentId));
    }
}
