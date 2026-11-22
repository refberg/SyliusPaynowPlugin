<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;
use Tests\Refberg\SyliusPaynowPlugin\Support\FakePaynow;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    if (!str_starts_with((string) $container->env(), 'test')) {
        return;
    }

    $services = $container->services();

    // Paynow traffic in tests goes to an in-memory fake of the Paynow sandbox; FakePaynow rejects any other host.
    $services->set(FakePaynow::class)->public();

    $services->set('refberg_paynow.http_client', MockHttpClient::class)
        ->args([service(FakePaynow::class), 'https://' . FakePaynow::HOST])
        ->public();
};
