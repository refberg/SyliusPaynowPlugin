<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Support;

use function getenv;
use function is_string;

/**
 * Settings of the optional tests against the real Paynow sandbox, read from environment variables.
 * The tests use the public sandbox shop keys from the Paynow documentation (FakePaynow::API_KEY).
 */
final class SandboxEnvironment
{
    public static function isEnabled(): bool
    {
        return '1' === self::value('PAYNOW_SANDBOX');
    }

    /**
     * Tests that wait for a person (or tests/Sandbox/pay.cjs) to pay the payment on the sandbox paywall.
     */
    public static function isManual(): bool
    {
        return self::isEnabled() && '1' === self::value('PAYNOW_SANDBOX_MANUAL');
    }

    private static function value(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value) && '' !== $value ? $value : null;
    }
}
