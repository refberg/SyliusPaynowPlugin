<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin\Config;

enum Environment: string
{
    case Sandbox = 'sandbox';
    case Production = 'production';
}
