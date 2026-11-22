<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Signature;

use SensitiveParameter;
use stdClass;
use function base64_encode;
use function hash_equals;
use function hash_hmac;
use function json_encode;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

final readonly class SignatureVerifier implements SignatureVerifierInterface
{
    private const HASH_ALGORITHM = 'sha256';

    public function signRequest(
        #[SensitiveParameter]
        string $apiKey,
        #[SensitiveParameter]
        string $signatureKey,
        string $idempotencyKey,
        string $body = '',
    ): string {
        $payload = json_encode([
            'headers' => ['Api-Key' => $apiKey, 'Idempotency-Key' => $idempotencyKey],
            'parameters' => new stdClass(),
            'body' => $body,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->hash($payload, $signatureKey);
    }

    public function verifyNotification(string $body, ?string $signature, #[SensitiveParameter] string $signatureKey): bool
    {
        if ('' === $signatureKey || '' === $body || null === $signature || '' === $signature) {
            return false;
        }

        return hash_equals($this->hash($body, $signatureKey), $signature);
    }

    private function hash(string $data, string $signatureKey): string
    {
        return base64_encode(hash_hmac(self::HASH_ALGORITHM, $data, $signatureKey, true));
    }
}
