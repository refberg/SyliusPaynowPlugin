<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Config;

enum Environment: string
{
    case Sandbox = 'sandbox';
    case Production = 'production';

    public function baseUrl(): string
    {
        return match ($this) {
            self::Sandbox => 'https://api.sandbox.paynow.pl',
            self::Production => 'https://api.paynow.pl',
        };
    }
}
