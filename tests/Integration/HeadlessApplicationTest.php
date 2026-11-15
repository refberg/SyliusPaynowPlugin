<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPaynowPlugin\Integration;

use Refberg\SyliusPaynowPlugin\PaynowGateway;
use Sylius\Bundle\ResourceBundle\Form\Registry\FormTypeRegistryInterface;
use Tests\Refberg\SyliusPaynowPlugin\HeadlessApplication\HeadlessKernel;

/**
 * Application without the shop, the admin panel and Twig Hooks.
 */
final class HeadlessApplicationTest extends IntegrationTestCase
{
    public function test_application_runs_without_the_shop_the_admin_and_twig_hooks(): void
    {
        $bundles = self::getContainer()->getParameter('kernel.bundles');
        foreach (['SyliusShopBundle', 'SyliusAdminBundle', 'SyliusTwigHooksBundle'] as $bundle) {
            self::assertArrayNotHasKey($bundle, $bundles);
        }
        self::assertTrue(self::service(FormTypeRegistryInterface::class, 'sylius.form_registry.payment_gateway_config')->has('gateway_config', PaynowGateway::FACTORY_NAME));
    }

    protected static function getKernelClass(): string
    {
        return HeadlessKernel::class;
    }
}
