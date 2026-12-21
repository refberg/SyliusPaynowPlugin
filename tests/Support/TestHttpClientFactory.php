<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Support;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * HTTP client used by the plugin in tests.
 *
 * By default every request goes to FakePaynow. Only with PAYNOW_SANDBOX=1 (manual sandbox tests)
 * a real client is used, restricted to the Paynow sandbox host: production is never reachable from tests.
 */
final class TestHttpClientFactory
{
    public static function create(FakePaynow $fakePaynow): HttpClientInterface
    {
        if (!SandboxEnvironment::isEnabled()) {
            return new MockHttpClient($fakePaynow, 'https://' . FakePaynow::HOST);
        }

        return new SandboxOnlyHttpClient(HttpClient::create());
    }
}
