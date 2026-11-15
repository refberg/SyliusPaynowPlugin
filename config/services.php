<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Refberg\SyliusPaynowPlugin\Form\Type\PaynowGatewayConfigurationType;
use Refberg\SyliusPaynowPlugin\PaynowGateway;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->private();

    // Admin: gateway configuration form
    $services->set(PaynowGatewayConfigurationType::class)
        ->tag('sylius.gateway_configuration_type', ['type' => PaynowGateway::FACTORY_NAME, 'label' => 'refberg_paynow.gateway_factory.refberg_paynow'])
        ->tag('form.type');
};
