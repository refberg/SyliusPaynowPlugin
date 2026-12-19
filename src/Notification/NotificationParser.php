<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Notification;

use JsonException;
use Refberg\SyliusPaynowPlugin\Api\Json;
use Refberg\SyliusPaynowPlugin\Config\PaynowCredentials;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifierInterface;
use function is_array;
use function is_string;
use function json_decode;
use function mb_strlen;
use function preg_match;
use const JSON_THROW_ON_ERROR;

/**
 * Verifies the "Signature" header of a Paynow notification against its raw body and extracts its identifiers.
 *
 * A body with a paymentId is a payment notification; a body with only a refundId is a refund notification.
 */
final readonly class NotificationParser implements NotificationParserInterface
{
    private const PAYMENT_ID_PATTERN = '/^[A-Za-z0-9-]{1,64}$/D';

    private const EXTERNAL_ID_MAX_LENGTH = 100;

    private const STATUS_PATTERN = '/^[A-Z_]{1,32}$/D';

    public function __construct(private SignatureVerifierInterface $signatureVerifier)
    {
    }

    public function parse(string $rawBody, ?string $signature, PaynowCredentials $credentials): Notification|RefundNotification|null
    {
        if (!$this->signatureVerifier->verifyNotification($rawBody, $signature, $credentials->signatureKey)) {
            return null;
        }

        try {
            $data = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data)) {
            return null;
        }

        $paymentId = Json::string($data, 'paymentId');
        if (null === $paymentId) {
            return self::refundNotification($data);
        }

        $externalId = Json::string($data, 'externalId');
        if (
            1 !== preg_match(self::PAYMENT_ID_PATTERN, $paymentId) ||
            null === $externalId ||
            mb_strlen($externalId) > self::EXTERNAL_ID_MAX_LENGTH
        ) {
            return null;
        }

        return new Notification($paymentId, $externalId);
    }

    /**
     * Parses a notification stored in PaymentRequest::$payload by Sylius' NotifyPayloadProcessor.
     */
    public function parseStoredPayload(mixed $payload, PaynowCredentials $credentials): Notification|RefundNotification|null
    {
        $httpRequest = is_array($payload) ? ($payload['http_request'] ?? null) : null;
        $content = is_array($httpRequest) ? ($httpRequest['content'] ?? null) : null;
        $headers = is_array($httpRequest) ? ($httpRequest['headers'] ?? null) : null;
        $signatures = is_array($headers) ? ($headers['signature'] ?? null) : null;
        $signature = is_array($signatures) ? ($signatures[0] ?? null) : null;
        if (!is_string($content) || !is_string($signature)) {
            return null;
        }

        return $this->parse($content, $signature, $credentials);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function refundNotification(array $data): ?RefundNotification
    {
        $refundId = Json::string($data, 'refundId');
        if (null === $refundId || 1 !== preg_match(self::PAYMENT_ID_PATTERN, $refundId)) {
            return null;
        }

        $status = Json::string($data, 'status');

        return new RefundNotification($refundId, null !== $status && 1 === preg_match(self::STATUS_PATTERN, $status) ? $status : null);
    }
}
