<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

return (new Configuration())
    ->addPathToExclude(__DIR__ . '/tests/TestApplication')
    // The skeleton has no Sylius code in src yet; the Payment Request handlers will use it.
    ->ignoreErrorsOnPackage('sylius/sylius', [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV]);
