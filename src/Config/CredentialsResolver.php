<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Config;

use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use function is_scalar;
use function sprintf;
use function trim;

final readonly class CredentialsResolver implements CredentialsResolverInterface
{
    public function supports(PaymentMethodInterface $paymentMethod): bool
    {
        $gatewayConfig = $paymentMethod->getGatewayConfig();
        if (!$gatewayConfig instanceof GatewayConfigInterface) {
            return false;
        }

        $factory = $gatewayConfig->getConfig()['factory'] ?? $gatewayConfig->getFactoryName();

        return PaynowGateway::FACTORY_NAME === $factory;
    }

    public function resolve(PaymentMethodInterface $paymentMethod): PaynowCredentials
    {
        $code = (string) $paymentMethod->getCode();
        if (!$this->supports($paymentMethod)) {
            throw new InvalidConfigurationException(sprintf('Payment method "%s" is not a Paynow payment method.', $code));
        }

        /** @var array<string, mixed> $config */
        $config = $paymentMethod->getGatewayConfig()?->getConfig() ?? [];

        $environment = Environment::tryFrom(self::string($config, PaynowGateway::CONFIG_ENVIRONMENT));
        if (null === $environment) {
            throw new InvalidConfigurationException(sprintf('Payment method "%s" has no valid Paynow environment.', $code));
        }

        $apiKey = self::string($config, PaynowGateway::CONFIG_API_KEY);
        $signatureKey = self::string($config, PaynowGateway::CONFIG_SIGNATURE_KEY);
        foreach ([PaynowGateway::CONFIG_API_KEY => $apiKey, PaynowGateway::CONFIG_SIGNATURE_KEY => $signatureKey] as $field => $value) {
            if ('' === $value) {
                throw new InvalidConfigurationException(sprintf('Payment method "%s" is missing the Paynow "%s" setting.', $code, $field));
            }
        }

        return new PaynowCredentials($apiKey, $signatureKey, $environment);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function string(array $config, string $key): string
    {
        $value = $config[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
