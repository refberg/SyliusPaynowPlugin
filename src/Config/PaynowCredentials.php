<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Config;

use LogicException;
use SensitiveParameter;

final readonly class PaynowCredentials
{
    /**
     * @param string $apiKey API key sent in the "Api-Key" header
     * @param string $signatureKey key of the HMAC-SHA256 request and notification signatures
     */
    public function __construct(
        #[SensitiveParameter]
        public string $apiKey,
        #[SensitiveParameter]
        public string $signatureKey,
        public Environment $environment,
    ) {
    }

    /**
     * Keeps secrets out of var_dump(), dump() and debug output.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'apiKey' => '***',
            'signatureKey' => '***',
            'environment' => $this->environment->value,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function __serialize(): array
    {
        throw new LogicException('Paynow credentials must not be serialized.');
    }
}
