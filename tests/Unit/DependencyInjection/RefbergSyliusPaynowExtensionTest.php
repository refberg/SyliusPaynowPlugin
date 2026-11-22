<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Unit\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Refberg\SyliusPaynowPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPaynowPlugin\DependencyInjection\RefbergSyliusPaynowExtension;
use Refberg\SyliusPaynowPlugin\Form\Type\PaynowGatewayConfigurationType;
use Refberg\SyliusPaynowPlugin\Signature\SignatureVerifierInterface;
use Sylius\TwigHooks\DependencyInjection\SyliusTwigHooksExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class RefbergSyliusPaynowExtensionTest extends TestCase
{
    public function test_every_injected_service_is_registered_under_its_interface(): void
    {
        $container = new ContainerBuilder();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        foreach ([CredentialsResolverInterface::class, SignatureVerifierInterface::class] as $id) {
            self::assertTrue($container->hasDefinition($id), $id);
            self::assertFalse($container->getDefinition($id)->isPublic(), $id);
        }
    }

    public function test_gateway_configuration_type_is_registered_for_the_paynow_gateway(): void
    {
        $container = new ContainerBuilder();

        (new RefbergSyliusPaynowExtension())->load([], $container);

        self::assertSame(
            [['type' => 'refberg_paynow', 'label' => 'refberg_paynow.gateway_factory.refberg_paynow']],
            $container->getDefinition(PaynowGatewayConfigurationType::class)->getTag('sylius.gateway_configuration_type'),
        );
    }

    public function test_admin_twig_hooks_are_prepended_when_twig_hooks_are_enabled(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new SyliusTwigHooksExtension());

        (new RefbergSyliusPaynowExtension())->prepend($container);

        $gatewayConfiguration = [
            'refberg_paynow' => [
                'template' => '@RefbergSyliusPaynowPlugin/admin/payment_method/gateway_configuration.html.twig',
                'priority' => 0,
            ],
        ];
        self::assertSame([['hooks' => [
            'sylius_admin.payment_method.create.content.form.sections.gateway_configuration.refberg_paynow' => $gatewayConfiguration,
            'sylius_admin.payment_method.update.content.form.sections.gateway_configuration.refberg_paynow' => $gatewayConfiguration,
        ]]], $container->getExtensionConfig('sylius_twig_hooks'));
    }

    public function test_no_twig_hooks_are_configured_without_twig_hooks(): void
    {
        $container = new ContainerBuilder();

        (new RefbergSyliusPaynowExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('sylius_twig_hooks'));
    }
}
