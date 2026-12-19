<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\Config;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolver;
use Refberg\SyliusPaynowPlugin\Config\Environment;
use Refberg\SyliusPaynowPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\PaymentMethod;
use function array_diff_key;
use function print_r;
use function serialize;

final class CredentialsResolverTest extends TestCase
{
    public function test_it_resolves_credentials(): void
    {
        $credentials = (new CredentialsResolver())->resolve(self::method(PaynowGateway::FACTORY_NAME, self::config()));

        self::assertSame('api-secret', $credentials->apiKey);
        self::assertSame('signature-secret', $credentials->signatureKey);
        self::assertSame(Environment::Sandbox, $credentials->environment);
    }

    public function test_it_trims_the_configuration(): void
    {
        $credentials = (new CredentialsResolver())->resolve(self::method(
            PaynowGateway::FACTORY_NAME,
            ['environment' => ' production ', 'api_key' => " api-secret\n", 'signature_key' => ' signature-secret '],
        ));

        self::assertSame('api-secret', $credentials->apiKey);
        self::assertSame('signature-secret', $credentials->signatureKey);
        self::assertSame(Environment::Production, $credentials->environment);
    }

    public function test_it_supports_only_the_paynow_factory(): void
    {
        $resolver = new CredentialsResolver();

        self::assertTrue($resolver->supports(self::method(PaynowGateway::FACTORY_NAME, [])));
        self::assertTrue($resolver->supports(self::method('other', ['factory' => PaynowGateway::FACTORY_NAME])));
        self::assertFalse($resolver->supports(self::method(PaynowGateway::FACTORY_NAME, ['factory' => 'offline'])));
        self::assertFalse($resolver->supports(self::method('offline', [])));
        self::assertFalse($resolver->supports(new PaymentMethod()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidConfigurations(): iterable
    {
        yield 'missing environment' => [array_diff_key(self::config(), ['environment' => true]), 'Payment method "PAYNOW" has no valid Paynow environment.'];
        yield 'unknown environment' => [['environment' => 'staging'] + self::config(), 'Payment method "PAYNOW" has no valid Paynow environment.'];
        yield 'missing API key' => [array_diff_key(self::config(), ['api_key' => true]), 'Payment method "PAYNOW" is missing the Paynow "api_key" setting.'];
        yield 'blank API key' => [['api_key' => '  '] + self::config(), 'Payment method "PAYNOW" is missing the Paynow "api_key" setting.'];
        yield 'non-scalar API key' => [['api_key' => ['api-secret']] + self::config(), 'Payment method "PAYNOW" is missing the Paynow "api_key" setting.'];
        yield 'empty signature key' => [['signature_key' => ''] + self::config(), 'Payment method "PAYNOW" is missing the Paynow "signature_key" setting.'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalidConfigurations')]
    public function test_it_rejects_invalid_configuration_without_revealing_secrets(array $config, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        (new CredentialsResolver())->resolve(self::method(PaynowGateway::FACTORY_NAME, $config));
    }

    public function test_it_rejects_another_gateway(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Payment method "PAYNOW" is not a Paynow payment method.');

        (new CredentialsResolver())->resolve(self::method('offline', self::config()));
    }

    public function test_secrets_stay_out_of_debug_output_and_serialization(): void
    {
        $credentials = (new CredentialsResolver())->resolve(self::method(PaynowGateway::FACTORY_NAME, self::config()));

        $output = print_r($credentials, true);
        self::assertStringNotContainsString('secret', $output);

        $this->expectException(LogicException::class);
        self::fail('Credentials must not be serializable: ' . serialize($credentials));
    }

    public function test_each_environment_has_its_api_base_url(): void
    {
        self::assertSame('https://api.sandbox.paynow.pl', Environment::Sandbox->baseUrl());
        self::assertSame('https://api.paynow.pl', Environment::Production->baseUrl());
    }

    /**
     * @return array<string, string>
     */
    private static function config(): array
    {
        return ['environment' => 'sandbox', 'api_key' => 'api-secret', 'signature_key' => 'signature-secret'];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function method(string $factory, array $config): PaymentMethod
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName($factory);
        $gatewayConfig->setConfig($config);
        $method = new PaymentMethod();
        $method->setCode('PAYNOW');
        $method->setGatewayConfig($gatewayConfig);

        return $method;
    }
}
