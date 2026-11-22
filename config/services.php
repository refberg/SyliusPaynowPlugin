<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Refberg\SyliusPaynowPlugin\Config\CredentialsResolver;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\Form\Type\PaynowGatewayConfigurationType;
use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifier;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifierInterface;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->private();

    // Configuration and Paynow signatures
    $services->set(CredentialsResolverInterface::class, CredentialsResolver::class);
    $services->set(SignatureVerifierInterface::class, SignatureVerifier::class);

    // Admin: gateway configuration form
    $services->set(PaynowGatewayConfigurationType::class)
        ->tag('sylius.gateway_configuration_type', ['type' => PaynowGateway::FACTORY_NAME, 'label' => 'refberg_paynow.gateway_factory.refberg_paynow'])
        ->tag('form.type');
};
