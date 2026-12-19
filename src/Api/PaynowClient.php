<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Api;

use JsonException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowApiException;
use Refberg\SyliusPaynowPlugin\Api\Exception\PaynowTransportException;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentCreated;
use Refberg\SyliusPaynowPlugin\Api\Model\PaymentStatus;
use Refberg\SyliusPaynowPlugin\Api\Model\RefundStatus;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifierInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use function bin2hex;
use function is_array;
use function is_int;
use function is_string;
use function json_encode;
use function parse_url;
use function preg_match;
use function random_bytes;
use function sprintf;
use function strlen;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Minimal Paynow REST API v3 client (Api-Key header and HMAC-SHA256 request signature).
 *
 * Logs only HTTP status codes, Paynow error types and identifiers. Request bodies, signatures,
 * credentials and Paynow error messages are never logged nor put into exception messages.
 */
final readonly class PaynowClient implements PaynowClientInterface
{
    private const PAYMENT_ID_PATTERN = '/^[A-Za-z0-9-]{1,64}$/D';

    private const ERROR_TYPE_PATTERN = '/^[A-Z0-9_]{1,64}$/D';

    private const STATUS_PATTERN = '/^[A-Z_]{1,32}$/D';

    private const IDEMPOTENCY_KEY_MAX_LENGTH = 45;

    private const EXPIRE_BODY = '{"expireRecoveredPayments":true}';

    public function __construct(
        private HttpClientInterface $httpClient,
        private SignatureVerifierInterface $signatureVerifier,
        private LoggerInterface $logger = new NullLogger(),
        private float $timeout = 15.0,
    ) {
    }

    public function createPayment(PaynowCredentials $credentials, array $payment, string $idempotencyKey): PaymentCreated
    {
        if ('' === $idempotencyKey || strlen($idempotencyKey) > self::IDEMPOTENCY_KEY_MAX_LENGTH) {
            throw new PaynowApiException('Paynow idempotency key must have 1 to 45 characters.', 0);
        }

        $amount = $payment['amount'] ?? null;
        $externalId = $payment['externalId'] ?? null;
        $buyer = $payment['buyer'] ?? null;
        $email = is_array($buyer) ? ($buyer['email'] ?? null) : null;
        if (!is_int($amount) || $amount <= 0 || !is_string($externalId) || '' === $externalId || !is_string($email) || '' === $email) {
            throw new PaynowApiException('Paynow payment needs amount, externalId and buyer.email.', 0);
        }

        try {
            // Encoded once: the signature must cover exactly the bytes that are sent.
            $body = json_encode($payment, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PaynowApiException('Paynow payment cannot be encoded as JSON.', 0);
        }

        $path = '/v3/payments';
        [$statusCode, $data] = $this->request($credentials, 'POST', $path, $idempotencyKey, $body);
        if (!self::isSuccess($statusCode)) {
            throw $this->apiError('Creating Paynow payment failed', $statusCode, $data, ['external_id' => $externalId, 'method' => 'POST', 'path' => $path]);
        }

        $paymentId = Json::string($data, 'paymentId');
        $status = Json::string($data, 'status');
        if (null === $paymentId || 1 !== preg_match(self::PAYMENT_ID_PATTERN, $paymentId) || null === $status || 1 !== preg_match(self::STATUS_PATTERN, $status)) {
            throw new PaynowApiException('Paynow payment response has no valid paymentId or status.', $statusCode);
        }

        $redirectUrl = $data['redirectUrl'] ?? null;
        if (null !== $redirectUrl && !self::isHttpsUrl($redirectUrl)) {
            throw new PaynowApiException('Paynow payment response has no valid redirect URL.', $statusCode);
        }

        $this->logger->info('Paynow payment created.', ['payment_id' => $paymentId, 'external_id' => $externalId]);

        return new PaymentCreated($paymentId, $status, $redirectUrl);
    }

    public function getPaymentStatus(PaynowCredentials $credentials, string $paymentId): PaymentStatus
    {
        if (1 !== preg_match(self::PAYMENT_ID_PATTERN, $paymentId)) {
            throw new PaynowApiException('Paynow payment ID is not valid.', 0);
        }

        $path = '/v3/payments/' . $paymentId . '/status';
        [$statusCode, $data] = $this->request($credentials, 'GET', $path, bin2hex(random_bytes(16)));
        if (!self::isSuccess($statusCode)) {
            throw $this->apiError('Reading Paynow payment status failed', $statusCode, $data, ['payment_id' => $paymentId, 'method' => 'GET', 'path' => $path]);
        }

        $status = Json::string($data, 'status');
        if (Json::string($data, 'paymentId') !== $paymentId || null === $status || 1 !== preg_match(self::STATUS_PATTERN, $status)) {
            throw new PaynowApiException('Paynow payment status response is incomplete.', $statusCode);
        }

        return new PaymentStatus($paymentId, $status);
    }

    public function expirePayment(PaynowCredentials $credentials, string $paymentId): void
    {
        if (1 !== preg_match(self::PAYMENT_ID_PATTERN, $paymentId)) {
            throw new PaynowApiException('Paynow payment ID is not valid.', 0);
        }

        $path = '/v3/payments/' . $paymentId . '/expire';
        [$statusCode, $data] = $this->request($credentials, 'PATCH', $path, bin2hex(random_bytes(16)), self::EXPIRE_BODY);
        if (!self::isSuccess($statusCode)) {
            throw $this->apiError('Expiring Paynow payment failed', $statusCode, $data, ['payment_id' => $paymentId, 'method' => 'PATCH', 'path' => $path]);
        }

        $this->logger->info('Paynow accepted the payment expire request.', ['payment_id' => $paymentId]);
    }

    public function createRefund(PaynowCredentials $credentials, string $paymentId, int $amount, string $idempotencyKey, ?string $notificationUrl = null): RefundStatus
    {
        if ('' === $idempotencyKey || strlen($idempotencyKey) > self::IDEMPOTENCY_KEY_MAX_LENGTH) {
            throw new PaynowApiException('Paynow idempotency key must have 1 to 45 characters.', 0);
        }

        if (1 !== preg_match(self::PAYMENT_ID_PATTERN, $paymentId)) {
            throw new PaynowApiException('Paynow payment ID is not valid.', 0);
        }

        if ($amount <= 0) {
            throw new PaynowApiException('Paynow refund amount must be positive.', 0);
        }

        $refund = ['amount' => $amount, 'reason' => 'RMA'];
        if (null !== $notificationUrl) {
            $refund['notificationUrl'] = $notificationUrl;
        }

        try {
            $body = json_encode($refund, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PaynowApiException('Paynow refund cannot be encoded as JSON.', 0);
        }

        $path = '/v3/payments/' . $paymentId . '/refunds';
        [$statusCode, $data] = $this->request($credentials, 'POST', $path, $idempotencyKey, $body);
        if (!self::isSuccess($statusCode)) {
            throw $this->apiError('Creating Paynow refund failed', $statusCode, $data, ['payment_id' => $paymentId, 'method' => 'POST', 'path' => $path]);
        }

        $refundId = Json::string($data, 'refundId');
        $status = Json::string($data, 'status');
        if (null === $refundId || 1 !== preg_match(self::PAYMENT_ID_PATTERN, $refundId) || null === $status || 1 !== preg_match(self::STATUS_PATTERN, $status)) {
            throw new PaynowApiException('Paynow refund response has no valid refundId or status.', $statusCode);
        }

        $this->logger->info('Paynow refund created.', ['payment_id' => $paymentId, 'refund_id' => $refundId]);

        return new RefundStatus($refundId, $status);
    }

    public function getRefundStatus(PaynowCredentials $credentials, string $refundId): RefundStatus
    {
        if (1 !== preg_match(self::PAYMENT_ID_PATTERN, $refundId)) {
            throw new PaynowApiException('Paynow refund ID is not valid.', 0);
        }

        $path = '/v3/refunds/' . $refundId . '/status';
        [$statusCode, $data] = $this->request($credentials, 'GET', $path, bin2hex(random_bytes(16)));
        if (!self::isSuccess($statusCode)) {
            throw $this->apiError('Reading Paynow refund status failed', $statusCode, $data, ['refund_id' => $refundId, 'method' => 'GET', 'path' => $path]);
        }

        $status = Json::string($data, 'status');
        if (Json::string($data, 'refundId') !== $refundId || null === $status || 1 !== preg_match(self::STATUS_PATTERN, $status)) {
            throw new PaynowApiException('Paynow refund status response is incomplete.', $statusCode);
        }

        return new RefundStatus($refundId, $status);
    }

    /**
     * @return array{int, array<array-key, mixed>}
     */
    private function request(PaynowCredentials $credentials, string $method, string $path, string $idempotencyKey, string $body = ''): array
    {
        try {
            $signature = $this->signatureVerifier->signRequest($credentials->apiKey, $credentials->signatureKey, $idempotencyKey, $body);
        } catch (JsonException) {
            throw new PaynowApiException('Paynow request cannot be signed.', 0);
        }

        $headers = [
            'Accept' => 'application/json',
            'Api-Key' => $credentials->apiKey,
            'Idempotency-Key' => $idempotencyKey,
            'Signature' => $signature,
        ];
        $options = [
            'max_redirects' => 0,
            'timeout' => $this->timeout,
        ];
        if ('' !== $body) {
            $headers['Content-Type'] = 'application/json';
            $options['body'] = $body;
        }
        $options['headers'] = $headers;

        try {
            $response = $this->httpClient->request($method, $credentials->environment->baseUrl() . $path, $options);
            $statusCode = $response->getStatusCode();

            try {
                $data = $response->toArray(false);
            } catch (DecodingExceptionInterface) {
                $data = [];
            }
        } catch (TransportExceptionInterface) {
            $this->logger->warning('Paynow API is unreachable.', ['method' => $method, 'path' => $path]);

            throw new PaynowTransportException('Could not reach Paynow API.');
        } catch (HttpClientExceptionInterface) {
            throw new PaynowTransportException('Paynow API returned an unreadable response.');
        }

        return [$statusCode, $data];
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<string, string> $context
     */
    private function apiError(string $message, int $statusCode, array $data, array $context): PaynowApiException
    {
        $errors = $data['errors'] ?? null;
        $first = is_array($errors) ? ($errors[0] ?? null) : null;
        $errorType = is_array($first) ? Json::string($first, 'errorType') : null;
        if (null !== $errorType && 1 !== preg_match(self::ERROR_TYPE_PATTERN, $errorType)) {
            $errorType = null;
        }

        $this->logger->error($message . '.', ['http_status' => $statusCode, 'paynow_error' => $errorType] + $context);

        return new PaynowApiException(
            sprintf('%s (HTTP %d%s).', $message, $statusCode, null !== $errorType ? ': ' . $errorType : ''),
            $statusCode,
            $errorType,
        );
    }

    private static function isSuccess(int $statusCode): bool
    {
        return $statusCode >= 200 && $statusCode < 300;
    }

    /**
     * @phpstan-assert-if-true string $url
     */
    private static function isHttpsUrl(mixed $url): bool
    {
        if (!is_string($url) || 1 === preg_match('/[\x00-\x20\x7F]/', $url)) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts) && 'https' === ($parts['scheme'] ?? null) && '' !== ($parts['host'] ?? '');
    }
}
