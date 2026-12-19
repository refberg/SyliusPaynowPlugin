<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Support;

use LogicException;
use OutOfBoundsException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use function array_filter;
use function array_keys;
use function array_map;
use function array_splice;
use function array_values;
use function base64_encode;
use function count;
use function explode;
use function hash_hmac;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function preg_match;
use function sprintf;
use function str_contains;
use function strlen;
use function strtolower;
use function trim;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * In-memory imitation of the Paynow sandbox REST API v3, used as MockHttpClient callback.
 *
 * Any request to a host other than the Paynow sandbox throws, so tests can never reach production.
 * Requests are authenticated (Api-Key) and signed (Signature) like the real API expects.
 */
final class FakePaynow
{
    public const HOST = 'api.sandbox.paynow.pl';

    /** Public example keys of the Paynow v3 documentation. */
    public const API_KEY = '97a55694-5478-43b5-b406-fb49ebfdd2b5';

    public const SIGNATURE_KEY = 'b305b996-bca5-4404-a0b7-2ccea3d2b64b';

    /** Keys of another Paynow shop. */
    public const OTHER_API_KEY = '5a1e3d2c-8f4b-4c6d-9e7a-0b1c2d3e4f50';

    public const OTHER_SIGNATURE_KEY = 'c7d8e9f0-1a2b-4c3d-8e4f-5a6b7c8d9e0f';

    private const SIGNATURE_KEYS = [self::API_KEY => self::SIGNATURE_KEY, self::OTHER_API_KEY => self::OTHER_SIGNATURE_KEY];

    /** @var array<string, array{paymentId: string, status: string, idempotencyKey: string, apiKey: string, request: array<array-key, mixed>}> */
    private array $payments = [];

    /** @var array<string, array{refundId: string, paymentId: string, status: string, idempotencyKey: string, request: array<array-key, mixed>}> */
    private array $refunds = [];

    /** @var list<array{method: string, path: string, body: string, headers: array<string, string>}> */
    private array $requests = [];

    /** @var list<array{int, string, string|null}> */
    private array $queuedFailures = [];

    private int $counter = 0;

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): ResponseInterface
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        if (self::HOST !== $host) {
            throw new LogicException(sprintf('Tests must not call "%s". Only the Paynow sandbox fake is available.', $host));
        }

        $path = $parts['path'] ?? '/';
        $body = is_string($options['body'] ?? null) ? $options['body'] : '';
        $headers = [];
        foreach ((array) ($options['headers'] ?? []) as $header) {
            if (is_string($header) && str_contains($header, ':')) {
                [$name, $value] = explode(':', $header, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }
        $this->requests[] = ['method' => $method, 'path' => $path, 'body' => $body, 'headers' => $headers];

        $idempotencyKey = $headers['idempotency-key'] ?? '';
        $apiKey = $headers['api-key'] ?? '';
        if (
            !isset(self::SIGNATURE_KEYS[$apiKey]) ||
            '' === $idempotencyKey ||
            strlen($idempotencyKey) > 45 ||
            self::sign($idempotencyKey, $body, $apiKey, self::SIGNATURE_KEYS[$apiKey]) !== ($headers['signature'] ?? null)
        ) {
            return self::error(401, 'UNAUTHORIZED', 'Unauthorized access');
        }

        foreach ($this->queuedFailures as $index => [$status, $errorType, $pathPattern]) {
            if (null === $pathPattern || 1 === preg_match($pathPattern, $path)) {
                array_splice($this->queuedFailures, $index, 1);

                return self::error($status, $errorType, 'Queued failure');
            }
        }

        return match (true) {
            'POST' === $method && '/v3/payments' === $path => $this->createPayment($body, $idempotencyKey, $apiKey),
            'GET' === $method && 1 === preg_match('#^/v3/payments/([^/]+)/status$#', $path, $matches) => $this->status($matches[1], $apiKey),
            'PATCH' === $method && 1 === preg_match('#^/v3/payments/([^/]+)/expire$#', $path, $matches) => $this->expire($matches[1], $body, $apiKey),
            'POST' === $method && 1 === preg_match('#^/v3/payments/([^/]+)/refunds$#', $path, $matches) => $this->createRefund($matches[1], $body, $idempotencyKey, $apiKey),
            'GET' === $method && 1 === preg_match('#^/v3/refunds/([^/]+)/status$#', $path, $matches) => $this->refundStatus($matches[1], $apiKey),
            default => self::error(404, 'NOT_FOUND', 'Not found'),
        };
    }

    public function setStatus(string $paymentId, string $status): void
    {
        $this->payment($paymentId);
        $this->payments[$paymentId]['status'] = $status;
    }

    /**
     * The next request (to a path matching $pathPattern, when given) fails with this HTTP status.
     */
    public function failNextRequest(int $httpStatus, string $errorType = 'SYSTEM_TEMPORARILY_UNAVAILABLE', ?string $pathPattern = null): void
    {
        $this->queuedFailures[] = [$httpStatus, $errorType, $pathPattern];
    }

    /**
     * @return array{paymentId: string, status: string, idempotencyKey: string, apiKey: string, request: array<array-key, mixed>}
     */
    public function payment(string $paymentId): array
    {
        return $this->payments[$paymentId] ?? throw new OutOfBoundsException(sprintf('Unknown fake Paynow payment "%s".', $paymentId));
    }

    /**
     * @return array<string, array{refundId: string, paymentId: string, status: string, idempotencyKey: string, request: array<array-key, mixed>}>
     */
    public function refunds(): array
    {
        return $this->refunds;
    }

    public function setRefundStatus(string $refundId, string $status): void
    {
        if (!isset($this->refunds[$refundId])) {
            throw new OutOfBoundsException(sprintf('Unknown fake Paynow refund "%s".', $refundId));
        }

        $this->refunds[$refundId]['status'] = $status;
    }

    /**
     * Body of the refund notification Paynow sends to the notificationUrl of a refund; tests sign it.
     */
    public static function refundNotificationBody(string $refundId, string $status, ?string $failureReason = null): string
    {
        $lines = [
            '{',
            sprintf('    "refundId": %s,', json_encode($refundId, JSON_THROW_ON_ERROR)),
            sprintf('    "status": %s%s', json_encode($status, JSON_THROW_ON_ERROR), null !== $failureReason ? ',' : ''),
        ];
        if (null !== $failureReason) {
            $lines[] = sprintf('    "failureReason": %s', json_encode($failureReason, JSON_THROW_ON_ERROR));
        }
        $lines[] = '}';

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    public function paymentIds(): array
    {
        return array_map(strval(...), array_keys($this->payments));
    }

    /**
     * @return list<array{method: string, path: string, body: string, headers: array<string, string>}>
     */
    public function requests(?string $method = null): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn (array $request): bool => null === $method || $request['method'] === $method,
        ));
    }

    /**
     * Request signature computed independently of the plugin's SignatureVerifier.
     */
    public static function sign(string $idempotencyKey, string $body, string $apiKey = self::API_KEY, string $signatureKey = self::SIGNATURE_KEY): string
    {
        $payload = sprintf(
            '{"headers":{"Api-Key":%s,"Idempotency-Key":%s},"parameters":{},"body":%s}',
            json_encode($apiKey, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            json_encode($idempotencyKey, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        return base64_encode(hash_hmac('sha256', $payload, $signatureKey, true));
    }

    private function createPayment(string $body, string $idempotencyKey, string $apiKey): MockResponse
    {
        foreach ($this->payments as $payment) {
            if ($payment['idempotencyKey'] === $idempotencyKey) {
                return $this->created($payment['paymentId']);
            }
        }

        $data = '' !== $body ? json_decode($body, true, 16, JSON_THROW_ON_ERROR) : [];
        $data = is_array($data) ? $data : [];
        $buyer = $data['buyer'] ?? null;
        if (
            !is_int($data['amount'] ?? null) ||
            !is_string($data['externalId'] ?? null) ||
            !is_string($data['description'] ?? null) ||
            !is_array($buyer) ||
            !is_string($buyer['email'] ?? null)
        ) {
            return self::error(400, 'VALIDATION_ERROR', 'Field amount, externalId, description or buyer.email is required');
        }

        $paymentId = sprintf('FAKE-PAY-%06d', ++$this->counter);
        $this->payments[$paymentId] = ['paymentId' => $paymentId, 'status' => 'NEW', 'idempotencyKey' => $idempotencyKey, 'apiKey' => $apiKey, 'request' => $data];

        return $this->created($paymentId);
    }

    private function created(string $paymentId): MockResponse
    {
        return self::json(201, [
            'redirectUrl' => 'https://paywall.sandbox.paynow.pl/' . $paymentId . '?token=fake',
            'paymentId' => $paymentId,
            'status' => $this->payments[$paymentId]['status'],
        ]);
    }

    private function status(string $paymentId, string $apiKey): MockResponse
    {
        if (!$this->hasPayment($paymentId, $apiKey)) {
            return self::error(404, 'NOT_FOUND', 'Payment not found');
        }

        return self::json(200, ['paymentId' => $paymentId, 'status' => $this->payments[$paymentId]['status']]);
    }

    /**
     * The docs list the statuses that can be expired, but not the response: the empty 200 and the 400 for
     * CONFIRMED or ABANDONED are assumptions to check in the sandbox.
     */
    private function expire(string $paymentId, string $body, string $apiKey): MockResponse
    {
        if (!$this->hasPayment($paymentId, $apiKey)) {
            return self::error(404, 'NOT_FOUND', 'Payment not found');
        }

        $data = json_decode($body, true, 16);
        if (!is_array($data) || !is_bool($data['expireRecoveredPayments'] ?? null)) {
            return self::error(400, 'VALIDATION_ERROR', 'Field expireRecoveredPayments is required');
        }

        $status = $this->payments[$paymentId]['status'];
        if (in_array($status, ['CONFIRMED', 'ABANDONED'], true)) {
            return self::error(400, 'VALIDATION_ERROR', 'Payment cannot be expired');
        }

        $this->payments[$paymentId]['status'] = 'EXPIRED';

        return new MockResponse('', ['http_code' => 200]);
    }

    /**
     * The docs show the 2xx response body only: 201, the 400 errors and their error types are assumptions to check in the sandbox.
     */
    private function createRefund(string $paymentId, string $body, string $idempotencyKey, string $apiKey): MockResponse
    {
        foreach ($this->refunds as $refund) {
            if ($refund['idempotencyKey'] === $idempotencyKey) {
                return self::json(201, ['refundId' => $refund['refundId'], 'status' => $refund['status']]);
            }
        }

        if (!$this->hasPayment($paymentId, $apiKey)) {
            return self::error(404, 'NOT_FOUND', 'Payment not found');
        }

        if ('CONFIRMED' !== $this->payments[$paymentId]['status']) {
            return self::error(400, 'VALIDATION_ERROR', 'Only confirmed payments can be refunded');
        }

        $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        $data = is_array($data) ? $data : [];
        $amount = $data['amount'] ?? null;
        $refunded = 0;
        foreach ($this->refunds as $refund) {
            if ($refund['paymentId'] === $paymentId && !in_array($refund['status'], ['FAILED', 'CANCELLED'], true)) {
                $refunded += is_int($refund['request']['amount'] ?? null) ? $refund['request']['amount'] : 0;
            }
        }
        $paymentAmount = $this->payments[$paymentId]['request']['amount'] ?? null;
        if (!is_int($amount) || !is_int($paymentAmount) || $amount <= 0 || $refunded + $amount > $paymentAmount) {
            return self::error(400, 'VALIDATION_ERROR', 'Refund amount is not valid');
        }

        $refundId = sprintf('FAKE-REF-%06d', count($this->refunds) + 1);
        $this->refunds[$refundId] = ['refundId' => $refundId, 'paymentId' => $paymentId, 'status' => 'PENDING', 'idempotencyKey' => $idempotencyKey, 'request' => $data];

        return self::json(201, ['refundId' => $refundId, 'status' => 'PENDING']);
    }

    private function refundStatus(string $refundId, string $apiKey): MockResponse
    {
        if (!isset($this->refunds[$refundId]) || !$this->hasPayment($this->refunds[$refundId]['paymentId'], $apiKey)) {
            return self::error(404, 'NOT_FOUND', 'Refund not found');
        }

        return self::json(200, ['refundId' => $refundId, 'status' => $this->refunds[$refundId]['status']]);
    }

    /**
     * A payment of another Paynow shop is answered like an unknown one: an assumption to check in the sandbox.
     */
    private function hasPayment(string $paymentId, string $apiKey): bool
    {
        return isset($this->payments[$paymentId]) && $this->payments[$paymentId]['apiKey'] === $apiKey;
    }

    private static function error(int $status, string $errorType, string $message): MockResponse
    {
        return self::json($status, ['statusCode' => $status, 'errors' => [['errorType' => $errorType, 'message' => $message]]]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(int $status, array $data): MockResponse
    {
        return new MockResponse(json_encode($data, JSON_THROW_ON_ERROR), [
            'http_code' => $status,
            'response_headers' => ['Content-Type' => 'application/json'],
        ]);
    }
}
