<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Refberg\SyliusPaynowPlugin\Api\PaynowClient;
use Refberg\SyliusPaynowPlugin\Api\PaynowClientInterface;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolver;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Form\Type\PaynowGatewayConfigurationType;
use Refberg\SyliusPaynowPlugin\Order\ExternalIdGenerator;
use Refberg\SyliusPaynowPlugin\Order\ExternalIdGeneratorInterface;
use Refberg\SyliusPaynowPlugin\Order\PaymentRequestBodyFactory;
use Refberg\SyliusPaynowPlugin\Order\PaymentRequestBodyFactoryInterface;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifierInterface;

return static function (ContainerConfigurator $container): void {
    $container->parameters()->set('refberg_paynow.http_timeout', 15.0);

    $services = $container->services();
    $services->defaults()->private();

    // Configuration and Paynow API
    $services->set(CredentialsResolverInterface::class, CredentialsResolver::class);
    $services->set(SignatureVerifierInterface::class, SignatureVerifier::class);

    // Override "refberg_paynow.http_client" to route Paynow traffic through a custom client (proxy, mock).
    $services->alias('refberg_paynow.http_client', 'http_client');

    $services->set(PaynowClientInterface::class, PaynowClient::class)
        ->args([
            service('refberg_paynow.http_client'),
            service(SignatureVerifierInterface::class),
            service('logger')->ignoreOnInvalid(),
            param('refberg_paynow.http_timeout'),
        ])
        ->tag('monolog.logger', ['channel' => 'paynow']);

    // Payments
    $services->set(ExternalIdGeneratorInterface::class, ExternalIdGenerator::class);
    $services->set(PaymentRequestBodyFactoryInterface::class, PaymentRequestBodyFactory::class)
        ->args([null]);

    // Admin: gateway configuration form
    $services->set(PaynowGatewayConfigurationType::class)
        ->tag('sylius.gateway_configuration_type', ['type' => PaynowGateway::FACTORY_NAME, 'label' => 'refberg_paynow.gateway_factory.refberg_paynow'])
        ->tag('form.type');
};
