<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowTransportException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
use Refberg\SyliusPaynowPlugin\Api\PaynowClient;
use Refberg\SyliusPaynowPlugin\Config\Environment;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use Tests\Refberg\SyliusPaynowPlugin\Support\MemoryLogger;
use function json_encode;
use function str_repeat;

final class PaynowClientTest extends TestCase
{
    private const IDEMPOTENCY_KEY = 'order-1-abcdef012345';

    private FakePaynow $paynow;

    private MemoryLogger $logger;

    protected function setUp(): void
    {
        $this->paynow = new FakePaynow();
        $this->logger = new MemoryLogger();
    }

    public function test_create_payment_sends_the_signed_body_and_returns_the_payment(): void
    {
        $created = $this->client()->createPayment(self::credentials(), self::payment(), self::IDEMPOTENCY_KEY);

        self::assertSame($this->paynow->paymentIds(), [$created->paymentId]);
        self::assertSame(PaymentStatus::STATUS_NEW, $created->status);
        self::assertSame('https://paywall.sandbox.paynow.pl/' . $created->paymentId . '?token=fake', $created->redirectUrl);

        $request = $this->paynow->requests('POST')[0];
        self::assertSame('/v3/payments', $request['path']);
        self::assertSame(
            '{"amount":1500,"currency":"PLN","externalId":"order-1/2","description":"Zam\u00f3wienie 1","buyer":{"email":"buyer@example.com"},"continueUrl":"https://shop.example/return"}',
            $request['body'],
        );
        self::assertSame(FakePaynow::API_KEY, $request['headers']['api-key']);
        self::assertSame(self::IDEMPOTENCY_KEY, $request['headers']['idempotency-key']);
        self::assertSame(FakePaynow::sign(self::IDEMPOTENCY_KEY, $request['body']), $request['headers']['signature']);
        self::assertSame('application/json', $request['headers']['accept']);
        self::assertSame('application/json', $request['headers']['content-type']);
        self::assertSame(['payment_id' => $created->paymentId, 'external_id' => 'order-1/2'], $this->logger->records[0]['context']);
    }

    public function test_repeating_the_request_with_the_same_idempotency_key_creates_one_payment(): void
    {
        $client = $this->client();

        $first = $client->createPayment(self::credentials(), self::payment(), self::IDEMPOTENCY_KEY);
        $second = $client->createPayment(self::credentials(), self::payment(), self::IDEMPOTENCY_KEY);

        self::assertSame($first->paymentId, $second->paymentId);
        self::assertCount(1, $this->paynow->paymentIds());
        self::assertSame(self::IDEMPOTENCY_KEY, $this->paynow->payment($first->paymentId)['idempotencyKey']);
    }

    public function test_production_uses_the_production_host_and_the_configured_timeout(): void
    {
        $calls = [];
        $client = new PaynowClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = [$method, $url, $options['timeout'] ?? null, $options['max_redirects'] ?? null];

            return new MockResponse((string) json_encode(['paymentId' => 'P-1', 'status' => 'NEW']), ['http_code' => 201]);
        }), new SignatureVerifier(), timeout: 7.5);

        $created = $client->createPayment(self::credentials(Environment::Production), self::payment(), self::IDEMPOTENCY_KEY);

        self::assertSame([['POST', 'https://api.paynow.pl/v3/payments', 7.5, 0]], $calls);
        self::assertNull($created->redirectUrl);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidCreateRequests(): iterable
    {
        yield 'empty idempotency key' => [self::payment(), ''];
        yield 'idempotency key of 46 characters' => [self::payment(), str_repeat('a', 46)];
        yield 'amount as string' => [['amount' => '1500'] + self::payment(), self::IDEMPOTENCY_KEY];
        yield 'zero amount' => [['amount' => 0] + self::payment(), self::IDEMPOTENCY_KEY];
        yield 'negative amount' => [['amount' => -1] + self::payment(), self::IDEMPOTENCY_KEY];
        yield 'missing external ID' => [['externalId' => null] + self::payment(), self::IDEMPOTENCY_KEY];
        yield 'empty external ID' => [['externalId' => ''] + self::payment(), self::IDEMPOTENCY_KEY];
        yield 'buyer not an object' => [['buyer' => 'buyer@example.com'] + self::payment(), self::IDEMPOTENCY_KEY];
        yield 'missing buyer email' => [['buyer' => []] + self::payment(), self::IDEMPOTENCY_KEY];
        yield 'empty buyer email' => [['buyer' => ['email' => '']] + self::payment(), self::IDEMPOTENCY_KEY];
        yield 'not encodable' => [['description' => "\xB1\x31"] + self::payment(), self::IDEMPOTENCY_KEY];
    }

    /**
     * @param array<string, mixed> $payment
     */
    #[DataProvider('invalidCreateRequests')]
    public function test_invalid_payment_is_rejected_without_calling_paynow(array $payment, string $idempotencyKey): void
    {
        try {
            $this->client()->createPayment(self::credentials(), $payment, $idempotencyKey);
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertSame(0, $exception->getHttpStatusCode());
        }

        self::assertSame([], $this->paynow->requests());
    }

    public function test_idempotency_key_of_45_characters_is_accepted(): void
    {
        $this->client()->createPayment(self::credentials(), self::payment(), str_repeat('a', 45));

        self::assertCount(1, $this->paynow->paymentIds());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidCreateResponses(): iterable
    {
        yield 'no payment ID' => [['status' => 'NEW'], 'no valid paymentId or status'];
        yield 'payment ID with a path' => [['paymentId' => '../x', 'status' => 'NEW'], 'no valid paymentId or status'];
        yield 'payment ID with a new line' => [['paymentId' => "P-1\n", 'status' => 'NEW'], 'no valid paymentId or status'];
        yield 'no status' => [['paymentId' => 'P-1'], 'no valid paymentId or status'];
        yield 'status in lower case' => [['paymentId' => 'P-1', 'status' => 'new'], 'no valid paymentId or status'];
        yield 'status with a lower case prefix' => [['paymentId' => 'P-1', 'status' => 'xNEW'], 'no valid paymentId or status'];
        yield 'status with a new line' => [['paymentId' => 'P-1', 'status' => "NEW\n"], 'no valid paymentId or status'];
        yield 'status of 33 characters' => [['paymentId' => 'P-1', 'status' => str_repeat('A', 33)], 'no valid paymentId or status'];
        yield 'plain HTTP redirect' => [['paymentId' => 'P-1', 'status' => 'NEW', 'redirectUrl' => 'http://paywall.paynow.pl/P-1'], 'no valid redirect URL'];
        yield 'javascript redirect' => [['paymentId' => 'P-1', 'status' => 'NEW', 'redirectUrl' => 'javascript:alert(1)'], 'no valid redirect URL'];
        yield 'redirect without host' => [['paymentId' => 'P-1', 'status' => 'NEW', 'redirectUrl' => 'https:///P-1'], 'no valid redirect URL'];
        yield 'redirect not a string' => [['paymentId' => 'P-1', 'status' => 'NEW', 'redirectUrl' => ['https://paywall.paynow.pl']], 'no valid redirect URL'];
        yield 'redirect with a space' => [['paymentId' => 'P-1', 'status' => 'NEW', 'redirectUrl' => 'https://paywall.paynow.pl/P-1 x'], 'no valid redirect URL'];
        yield 'redirect with a new line' => [['paymentId' => 'P-1', 'status' => 'NEW', 'redirectUrl' => "https://paywall.paynow.pl/P-1\n"], 'no valid redirect URL'];
        yield 'redirect with a delete character' => [['paymentId' => 'P-1', 'status' => 'NEW', 'redirectUrl' => "https://paywall.paynow.pl/P-1\x7f"], 'no valid redirect URL'];
    }

    /**
     * @param array<string, mixed> $response
     */
    #[DataProvider('invalidCreateResponses')]
    public function test_create_payment_rejects_an_invalid_response(array $response, string $message): void
    {
        $client = new PaynowClient(new MockHttpClient(new MockResponse((string) json_encode($response), ['http_code' => 201])), new SignatureVerifier());

        try {
            $client->createPayment(self::credentials(), self::payment(), self::IDEMPOTENCY_KEY);
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
            self::assertSame(201, $exception->getHttpStatusCode());
        }
    }

    public function test_get_payment_status_reads_the_current_status(): void
    {
        $client = $this->client();
        $paymentId = $client->createPayment(self::credentials(), self::payment(), self::IDEMPOTENCY_KEY)->paymentId;
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        $status = $client->getPaymentStatus(self::credentials(), $paymentId);
        $client->getPaymentStatus(self::credentials(), $paymentId);

        self::assertSame($paymentId, $status->paymentId);
        self::assertSame(PaymentStatus::STATUS_CONFIRMED, $status->status);

        [$first, $second] = $this->paynow->requests('GET');
        self::assertSame('/v3/payments/' . $paymentId . '/status', $first['path']);
        self::assertSame('', $first['body']);
        self::assertArrayNotHasKey('content-type', $first['headers']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first['headers']['idempotency-key']);
        self::assertNotSame($first['headers']['idempotency-key'], $second['headers']['idempotency-key']);
    }

    public function test_unknown_payment_is_reported_as_not_found(): void
    {
        try {
            $this->client()->getPaymentStatus(self::credentials(), 'NOLV-8F9-08K-WGD');
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertTrue($exception->isNotFound());
            self::assertSame('NOT_FOUND', $exception->getErrorType());
            self::assertSame('Reading Paynow payment status failed (HTTP 404: NOT_FOUND).', $exception->getMessage());
        }

        self::assertSame([
            'http_status' => 404,
            'paynow_error' => 'NOT_FOUND',
            'payment_id' => 'NOLV-8F9-08K-WGD',
            'method' => 'GET',
            'path' => '/v3/payments/NOLV-8F9-08K-WGD/status',
        ], $this->logger->records[0]['context']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function incompleteStatusResponses(): iterable
    {
        yield 'another payment' => [['paymentId' => 'OTHER-1', 'status' => 'CONFIRMED']];
        yield 'no status' => [['paymentId' => 'NOLV-8F9-08K-WGD']];
        yield 'status in lower case' => [['paymentId' => 'NOLV-8F9-08K-WGD', 'status' => 'confirmed']];
        yield 'status with a lower case prefix' => [['paymentId' => 'NOLV-8F9-08K-WGD', 'status' => 'xCONFIRMED']];
        yield 'status with a new line' => [['paymentId' => 'NOLV-8F9-08K-WGD', 'status' => "CONFIRMED\n"]];
        yield 'status of 33 characters' => [['paymentId' => 'NOLV-8F9-08K-WGD', 'status' => str_repeat('A', 33)]];
    }

    /**
     * @param array<string, mixed> $response
     */
    #[DataProvider('incompleteStatusResponses')]
    public function test_incomplete_status_response_is_rejected(array $response): void
    {
        $client = new PaynowClient(new MockHttpClient(new MockResponse((string) json_encode($response), ['http_code' => 200])), new SignatureVerifier());

        $this->expectException(PaynowApiException::class);
        $this->expectExceptionMessage('incomplete');

        $client->getPaymentStatus(self::credentials(), 'NOLV-8F9-08K-WGD');
    }

    public function test_unknown_status_of_32_characters_is_accepted(): void
    {
        $client = new PaynowClient(new MockHttpClient(new MockResponse((string) json_encode(['paymentId' => 'NOLV-8F9-08K-WGD', 'status' => str_repeat('A', 31) . '_']), ['http_code' => 200])), new SignatureVerifier());

        self::assertSame(str_repeat('A', 31) . '_', $client->getPaymentStatus(self::credentials(), 'NOLV-8F9-08K-WGD')->status);
    }

    public function test_invalid_payment_id_is_rejected_without_calling_paynow(): void
    {
        foreach (['', '../x', 'NOLV-8F9/status', str_repeat('A', 65), "NOLV-8F9-08K-WGD\n"] as $paymentId) {
            try {
                $this->client()->getPaymentStatus(self::credentials(), $paymentId);
                self::fail('Expected an exception.');
            } catch (PaynowApiException $exception) {
                self::assertSame(0, $exception->getHttpStatusCode());
            }
        }

        self::assertSame([], $this->paynow->requests());
    }

    public function test_expire_payment_sends_the_signed_patch_that_also_expires_recovered_payments(): void
    {
        $client = $this->client();
        $paymentId = $client->createPayment(self::credentials(), self::payment(), self::IDEMPOTENCY_KEY)->paymentId;

        $client->expirePayment(self::credentials(), $paymentId);

        self::assertSame(PaymentStatus::STATUS_EXPIRED, $this->paynow->payment($paymentId)['status']);
        $request = $this->paynow->requests('PATCH')[0];
        self::assertSame('/v3/payments/' . $paymentId . '/expire', $request['path']);
        self::assertSame('{"expireRecoveredPayments":true}', $request['body']);
        self::assertSame('application/json', $request['headers']['content-type']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $request['headers']['idempotency-key']);
        self::assertSame(FakePaynow::sign($request['headers']['idempotency-key'], $request['body']), $request['headers']['signature']);
        self::assertSame(['payment_id' => $paymentId], $this->logger->records[1]['context']);
    }

    public function test_expire_payment_rejected_by_paynow_keeps_the_error_type(): void
    {
        $client = $this->client();
        $paymentId = $client->createPayment(self::credentials(), self::payment(), self::IDEMPOTENCY_KEY)->paymentId;
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        try {
            $client->expirePayment(self::credentials(), $paymentId);
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertSame(400, $exception->getHttpStatusCode());
            self::assertSame('VALIDATION_ERROR', $exception->getErrorType());
            self::assertSame('Expiring Paynow payment failed (HTTP 400: VALIDATION_ERROR).', $exception->getMessage());
        }

        self::assertSame(PaymentStatus::STATUS_CONFIRMED, $this->paynow->payment($paymentId)['status']);
        self::assertSame([
            'http_status' => 400,
            'paynow_error' => 'VALIDATION_ERROR',
            'payment_id' => $paymentId,
            'method' => 'PATCH',
            'path' => '/v3/payments/' . $paymentId . '/expire',
        ], $this->logger->records[1]['context']);
    }

    public function test_expire_payment_server_error_is_transient(): void
    {
        $this->paynow->failNextRequest(503);

        try {
            $this->client()->expirePayment(self::credentials(), 'NOLV-8F9-08K-WGD');
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertTrue($exception->isTransient());
        }
    }

    public function test_expire_payment_with_an_invalid_payment_id_does_not_call_paynow(): void
    {
        foreach (['', '../x', 'NOLV-8F9/status', str_repeat('A', 65), "NOLV-8F9-08K-WGD\n"] as $paymentId) {
            try {
                $this->client()->expirePayment(self::credentials(), $paymentId);
                self::fail('Expected an exception.');
            } catch (PaynowApiException $exception) {
                self::assertSame(0, $exception->getHttpStatusCode());
            }
        }

        self::assertSame([], $this->paynow->requests());
    }

    public function test_create_refund_sends_the_signed_body_and_returns_the_refund(): void
    {
        $client = $this->client();
        $paymentId = $this->confirmedPayment($client);

        $refund = $client->createRefund(self::credentials(), $paymentId, 1500, self::IDEMPOTENCY_KEY);

        self::assertSame('FAKE-REF-000001', $refund->refundId);
        self::assertSame(RefundStatus::STATUS_PENDING, $refund->status);
        $request = $this->paynow->requests('POST')[1];
        self::assertSame('/v3/payments/' . $paymentId . '/refunds', $request['path']);
        self::assertSame('{"amount":1500,"reason":"RMA"}', $request['body']);
        self::assertSame('application/json', $request['headers']['content-type']);
        self::assertSame(self::IDEMPOTENCY_KEY, $request['headers']['idempotency-key']);
        self::assertSame(FakePaynow::sign(self::IDEMPOTENCY_KEY, $request['body']), $request['headers']['signature']);
        self::assertSame('Paynow refund created.', $this->logger->records[1]['message']);
        self::assertSame(['payment_id' => $paymentId, 'refund_id' => 'FAKE-REF-000001'], $this->logger->records[1]['context']);
    }

    public function test_create_refund_sends_the_notification_url_without_escaped_slashes(): void
    {
        $client = $this->client();
        $paymentId = $this->confirmedPayment($client);

        $client->createRefund(self::credentials(), $paymentId, 1, str_repeat('a', 45), 'https://shop.example/paynow/refunds');

        self::assertSame('{"amount":1,"reason":"RMA","notificationUrl":"https://shop.example/paynow/refunds"}', $this->paynow->requests('POST')[1]['body']);
    }

    /**
     * @return iterable<string, array{string, int, string, string|null}>
     */
    public static function invalidRefundRequests(): iterable
    {
        yield 'empty idempotency key' => ['NOLV-8F9-08K-WGD', 1500, '', null];
        yield 'idempotency key of 46 characters' => ['NOLV-8F9-08K-WGD', 1500, str_repeat('a', 46), null];
        yield 'empty payment ID' => ['', 1500, self::IDEMPOTENCY_KEY, null];
        yield 'payment ID with a path' => ['../x', 1500, self::IDEMPOTENCY_KEY, null];
        yield 'zero amount' => ['NOLV-8F9-08K-WGD', 0, self::IDEMPOTENCY_KEY, null];
        yield 'negative amount' => ['NOLV-8F9-08K-WGD', -1, self::IDEMPOTENCY_KEY, null];
        yield 'notification URL not encodable' => ['NOLV-8F9-08K-WGD', 1500, self::IDEMPOTENCY_KEY, "https://shop.example/\xB1"];
    }

    #[DataProvider('invalidRefundRequests')]
    public function test_invalid_refund_is_rejected_without_calling_paynow(string $paymentId, int $amount, string $idempotencyKey, ?string $notificationUrl): void
    {
        try {
            $this->client()->createRefund(self::credentials(), $paymentId, $amount, $idempotencyKey, $notificationUrl);
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertSame(0, $exception->getHttpStatusCode());
        }

        self::assertSame([], $this->paynow->requests());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidRefundResponses(): iterable
    {
        yield 'no refund ID' => [['status' => 'PENDING']];
        yield 'refund ID with a path' => [['refundId' => '../x', 'status' => 'PENDING']];
        yield 'no status' => [['refundId' => 'RE6-9YD-ULU-MRL']];
        yield 'status in lower case' => [['refundId' => 'RE6-9YD-ULU-MRL', 'status' => 'pending']];
    }

    /**
     * @param array<string, mixed> $response
     */
    #[DataProvider('invalidRefundResponses')]
    public function test_create_refund_rejects_an_invalid_response(array $response): void
    {
        $client = new PaynowClient(new MockHttpClient(new MockResponse((string) json_encode($response), ['http_code' => 201])), new SignatureVerifier());

        try {
            $client->createRefund(self::credentials(), 'NOLV-8F9-08K-WGD', 1500, self::IDEMPOTENCY_KEY);
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertSame('Paynow refund response has no valid refundId or status.', $exception->getMessage());
            self::assertSame(201, $exception->getHttpStatusCode());
        }
    }

    public function test_create_refund_rejected_by_paynow_keeps_the_error_type(): void
    {
        $this->paynow->failNextRequest(400, 'INSUFFICIENT_BALANCE_FUNDS');

        try {
            $this->client()->createRefund(self::credentials(), 'NOLV-8F9-08K-WGD', 1500, self::IDEMPOTENCY_KEY);
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertSame('INSUFFICIENT_BALANCE_FUNDS', $exception->getErrorType());
            self::assertSame('Creating Paynow refund failed (HTTP 400: INSUFFICIENT_BALANCE_FUNDS).', $exception->getMessage());
        }

        self::assertSame([
            'http_status' => 400,
            'paynow_error' => 'INSUFFICIENT_BALANCE_FUNDS',
            'payment_id' => 'NOLV-8F9-08K-WGD',
            'method' => 'POST',
            'path' => '/v3/payments/NOLV-8F9-08K-WGD/refunds',
        ], $this->logger->records[0]['context']);
    }

    public function test_get_refund_status_reads_the_current_status(): void
    {
        $client = $this->client();
        $refundId = $client->createRefund(self::credentials(), $this->confirmedPayment($client), 1500, self::IDEMPOTENCY_KEY)->refundId;
        $this->paynow->setRefundStatus($refundId, RefundStatus::STATUS_SUCCESSFUL);

        $status = $client->getRefundStatus(self::credentials(), $refundId);
        $client->getRefundStatus(self::credentials(), $refundId);

        self::assertSame($refundId, $status->refundId);
        self::assertSame(RefundStatus::STATUS_SUCCESSFUL, $status->status);

        [$first, $second] = $this->paynow->requests('GET');
        self::assertSame('/v3/refunds/' . $refundId . '/status', $first['path']);
        self::assertSame('', $first['body']);
        self::assertArrayNotHasKey('content-type', $first['headers']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first['headers']['idempotency-key']);
        self::assertSame(FakePaynow::sign($first['headers']['idempotency-key'], ''), $first['headers']['signature']);
        self::assertNotSame($first['headers']['idempotency-key'], $second['headers']['idempotency-key']);
    }

    public function test_unknown_refund_is_reported_as_not_found(): void
    {
        try {
            $this->client()->getRefundStatus(self::credentials(), 'RE6-9YD-ULU-MRL');
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertTrue($exception->isNotFound());
            self::assertSame('Reading Paynow refund status failed (HTTP 404: NOT_FOUND).', $exception->getMessage());
        }

        self::assertSame([
            'http_status' => 404,
            'paynow_error' => 'NOT_FOUND',
            'refund_id' => 'RE6-9YD-ULU-MRL',
            'method' => 'GET',
            'path' => '/v3/refunds/RE6-9YD-ULU-MRL/status',
        ], $this->logger->records[0]['context']);
    }

    public function test_get_refund_status_server_error_is_transient(): void
    {
        $this->paynow->failNextRequest(503);

        try {
            $this->client()->getRefundStatus(self::credentials(), 'RE6-9YD-ULU-MRL');
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertTrue($exception->isTransient());
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function incompleteRefundStatusResponses(): iterable
    {
        yield 'another refund' => [['refundId' => 'OTHER-1', 'status' => 'SUCCESSFUL']];
        yield 'no refund ID' => [['status' => 'SUCCESSFUL']];
        yield 'no status' => [['refundId' => 'RE6-9YD-ULU-MRL']];
        yield 'status in lower case' => [['refundId' => 'RE6-9YD-ULU-MRL', 'status' => 'successful']];
        yield 'status with a lower case prefix' => [['refundId' => 'RE6-9YD-ULU-MRL', 'status' => 'xSUCCESSFUL']];
        yield 'status with a new line' => [['refundId' => 'RE6-9YD-ULU-MRL', 'status' => "SUCCESSFUL\n"]];
        yield 'status of 33 characters' => [['refundId' => 'RE6-9YD-ULU-MRL', 'status' => str_repeat('A', 33)]];
    }

    /**
     * @param array<string, mixed> $response
     */
    #[DataProvider('incompleteRefundStatusResponses')]
    public function test_incomplete_refund_status_response_is_rejected(array $response): void
    {
        $client = new PaynowClient(new MockHttpClient(new MockResponse((string) json_encode($response), ['http_code' => 200])), new SignatureVerifier());

        $this->expectException(PaynowApiException::class);
        $this->expectExceptionMessage('Paynow refund status response is incomplete.');

        $client->getRefundStatus(self::credentials(), 'RE6-9YD-ULU-MRL');
    }

    public function test_get_refund_status_with_an_invalid_refund_id_does_not_call_paynow(): void
    {
        foreach (['', '../x', 'RE6-9YD/status', str_repeat('A', 65), "RE6-9YD-ULU-MRL\n"] as $refundId) {
            try {
                $this->client()->getRefundStatus(self::credentials(), $refundId);
                self::fail('Expected an exception.');
            } catch (PaynowApiException $exception) {
                self::assertSame(0, $exception->getHttpStatusCode());
            }
        }

        self::assertSame([], $this->paynow->requests());
    }

    public function test_credentials_that_cannot_be_signed_are_rejected_without_calling_paynow(): void
    {
        $this->expectException(PaynowApiException::class);
        $this->expectExceptionMessage('cannot be signed');

        try {
            $this->client()->getPaymentStatus(new PaynowCredentials("\xB1", FakePaynow::SIGNATURE_KEY, Environment::Sandbox), 'NOLV-8F9-08K-WGD');
        } finally {
            self::assertSame([], $this->paynow->requests());
        }
    }

    public function test_rejected_credentials_are_an_authentication_failure_without_secrets_in_the_message_or_log(): void
    {
        $credentials = new PaynowCredentials('wrong-api-key', FakePaynow::SIGNATURE_KEY, Environment::Sandbox);

        try {
            $this->client()->createPayment($credentials, self::payment(), self::IDEMPOTENCY_KEY);
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertTrue($exception->isAuthenticationFailure());
            self::assertSame('Creating Paynow payment failed (HTTP 401: UNAUTHORIZED).', $exception->getMessage());
        }

        $signature = $this->paynow->requests()[0]['headers']['signature'];
        $logged = (string) json_encode($this->logger->records);
        foreach (['wrong-api-key', FakePaynow::SIGNATURE_KEY, $signature, 'buyer@example.com'] as $secret) {
            self::assertStringNotContainsString($secret, $exception->getMessage());
            self::assertStringNotContainsString($secret, $logged);
        }
    }

    public function test_wrong_signature_key_is_rejected_by_paynow(): void
    {
        $credentials = new PaynowCredentials(FakePaynow::API_KEY, 'wrong-signature-key', Environment::Sandbox);

        $this->expectException(PaynowApiException::class);
        $this->expectExceptionMessage('HTTP 401');

        $this->client()->getPaymentStatus($credentials, 'NOLV-8F9-08K-WGD');
    }

    public function test_validation_error_keeps_the_error_type_but_not_the_paynow_message(): void
    {
        $payment = self::payment();
        unset($payment['description']);

        try {
            $this->client()->createPayment(self::credentials(), $payment, self::IDEMPOTENCY_KEY);
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertSame(400, $exception->getHttpStatusCode());
            self::assertSame('VALIDATION_ERROR', $exception->getErrorType());
            self::assertSame('Creating Paynow payment failed (HTTP 400: VALIDATION_ERROR).', $exception->getMessage());
            self::assertStringNotContainsString('is required', $exception->getMessage());
        }

        self::assertSame('Creating Paynow payment failed.', $this->logger->records[0]['message']);
        self::assertSame([
            'http_status' => 400,
            'paynow_error' => 'VALIDATION_ERROR',
            'external_id' => 'order-1/2',
            'method' => 'POST',
            'path' => '/v3/payments',
        ], $this->logger->records[0]['context']);
        self::assertStringNotContainsString('is required', (string) json_encode($this->logger->records));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unexpectedErrorTypes(): iterable
    {
        yield 'lower case' => ['validation_error'];
        yield 'new line' => ["VALIDATION_ERROR\n"];
        yield '65 characters' => [str_repeat('A', 65)];
    }

    #[DataProvider('unexpectedErrorTypes')]
    public function test_unexpected_error_type_is_neither_kept_nor_logged(string $errorType): void
    {
        $client = new PaynowClient(new MockHttpClient(new MockResponse((string) json_encode(['errors' => [['errorType' => $errorType]]]), ['http_code' => 400])), new SignatureVerifier(), $this->logger);

        try {
            $client->getPaymentStatus(self::credentials(), 'NOLV-8F9-08K-WGD');
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertNull($exception->getErrorType());
            self::assertSame('Reading Paynow payment status failed (HTTP 400).', $exception->getMessage());
        }

        self::assertNull($this->logger->records[0]['context']['paynow_error']);
    }

    public function test_error_type_of_64_characters_is_kept(): void
    {
        $errorType = str_repeat('A', 63) . '1';
        $client = new PaynowClient(new MockHttpClient(new MockResponse((string) json_encode(['errors' => [['errorType' => $errorType]]]), ['http_code' => 400])), new SignatureVerifier());

        try {
            $client->getPaymentStatus(self::credentials(), 'NOLV-8F9-08K-WGD');
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertSame($errorType, $exception->getErrorType());
        }
    }

    public function test_server_errors_and_throttling_are_transient(): void
    {
        foreach ([500, 503, 408, 429] as $status) {
            $this->paynow->failNextRequest($status);

            try {
                $this->client()->getPaymentStatus(self::credentials(), 'NOLV-8F9-08K-WGD');
                self::fail('Expected an exception.');
            } catch (PaynowApiException $exception) {
                self::assertTrue($exception->isTransient(), (string) $status);
                self::assertSame('SYSTEM_TEMPORARILY_UNAVAILABLE', $exception->getErrorType());
            }
        }
    }

    public function test_error_without_error_type(): void
    {
        $client = new PaynowClient(new MockHttpClient(new MockResponse('<html>Bad gateway</html>', ['http_code' => 502])), new SignatureVerifier());

        try {
            $client->getPaymentStatus(self::credentials(), 'NOLV-8F9-08K-WGD');
            self::fail('Expected an exception.');
        } catch (PaynowApiException $exception) {
            self::assertNull($exception->getErrorType());
            self::assertSame('Reading Paynow payment status failed (HTTP 502).', $exception->getMessage());
        }
    }

    public function test_network_failure_is_a_transport_exception(): void
    {
        $client = new PaynowClient(new MockHttpClient(static fn (): MockResponse => throw new TransportException('timeout')), new SignatureVerifier(), $this->logger);

        try {
            $client->getPaymentStatus(self::credentials(), 'NOLV-8F9-08K-WGD');
            self::fail('Expected an exception.');
        } catch (PaynowTransportException) {
        }

        self::assertSame(['method' => 'GET', 'path' => '/v3/payments/NOLV-8F9-08K-WGD/status'], $this->logger->records[0]['context']);
    }

    public function test_redirects_are_never_followed(): void
    {
        foreach ([300, 302] as $status) {
            $client = new PaynowClient(new MockHttpClient(new MockResponse((string) json_encode(['paymentId' => 'NOLV-8F9-08K-WGD', 'status' => 'CONFIRMED']), [
                'http_code' => $status,
                'response_headers' => ['Location' => 'https://evil.example/'],
            ])), new SignatureVerifier());

            try {
                $client->getPaymentStatus(self::credentials(), 'NOLV-8F9-08K-WGD');
                self::fail('Expected an exception.');
            } catch (PaynowApiException $exception) {
                self::assertSame($status, $exception->getHttpStatusCode());
            }
        }
    }

    private function client(): PaynowClient
    {
        return new PaynowClient(new MockHttpClient($this->paynow, 'https://' . FakePaynow::HOST), new SignatureVerifier(), $this->logger);
    }

    private function confirmedPayment(PaynowClient $client): string
    {
        $paymentId = $client->createPayment(self::credentials(), self::payment(), 'payment-key')->paymentId;
        $this->paynow->setStatus($paymentId, PaymentStatus::STATUS_CONFIRMED);

        return $paymentId;
    }

    private static function credentials(Environment $environment = Environment::Sandbox): PaynowCredentials
    {
        return new PaynowCredentials(FakePaynow::API_KEY, FakePaynow::SIGNATURE_KEY, $environment);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payment(): array
    {
        return [
            'amount' => 1500,
            'currency' => 'PLN',
            'externalId' => 'order-1/2',
            'description' => 'Zamówienie 1',
            'buyer' => ['email' => 'buyer@example.com'],
            'continueUrl' => 'https://shop.example/return',
        ];
    }
}
