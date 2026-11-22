<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Signature;

use JsonException;
use SensitiveParameter;

/**
 * Calculates and verifies Paynow signatures: Base64 of HMAC-SHA256 with the signature key.
 */
interface SignatureVerifierInterface
{
    /**
     * Signature of an API v3 request: the compact JSON of the headers, the query parameters and the body.
     * The query parameters are always empty: no supported endpoint uses them.
     *
     * @param string $body exactly the request body that is sent, '' for requests without a body
     *
     * @throws JsonException
     */
    public function signRequest(
        #[SensitiveParameter]
        string $apiKey,
        #[SensitiveParameter]
        string $signatureKey,
        string $idempotencyKey,
        string $body = '',
    ): string;

    /**
     * Verifies the "Signature" header of a notification against its raw body.
     */
    public function verifyNotification(string $body, ?string $signature, #[SensitiveParameter] string $signatureKey): bool;
}
