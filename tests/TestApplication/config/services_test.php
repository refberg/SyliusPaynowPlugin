<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use Tests\Refberg\SyliusPaynowPlugin\Support\TestHttpClientFactory;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    if (!str_starts_with((string) $container->env(), 'test')) {
        return;
    }

    $services = $container->services();

    // Paynow traffic in tests goes to an in-memory fake of the Paynow sandbox; FakePaynow rejects any
    // other host. Only PAYNOW_SANDBOX=1 switches to the real sandbox (see tests/Sandbox).
    $services->set(FakePaynow::class)->public();

    $services->set('refberg_paynow.http_client', HttpClientInterface::class)
        ->factory([TestHttpClientFactory::class, 'create'])
        ->args([service(FakePaynow::class)])
        ->public();
};
