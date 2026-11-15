<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin;

use Refberg\SyliusPaynowPlugin\DependencyInjection\RefbergSyliusPaynowExtension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use function dirname;

final class RefbergSyliusPaynowPlugin extends Bundle
{
    public function getContainerExtension(): ExtensionInterface
    {
        if (!$this->extension instanceof ExtensionInterface) {
            $this->extension = new RefbergSyliusPaynowExtension();
        }

        return $this->extension;
    }

    public function getPath(): string
    {
        return dirname(__DIR__);
    }
}
