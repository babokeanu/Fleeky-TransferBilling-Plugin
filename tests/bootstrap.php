<?php

// Test bootstrap: Composer autoloads our classes and the Plenty plugin-interface stubs
// (dev-only package), so Plenty contracts can be mocked in unit tests.
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/TestContainer.php';
// Broken stub file (`use\Contracts;`), see tests/Shims/WarehouseRepositoryContract.php.
require __DIR__ . '/Shims/WarehouseRepositoryContract.php';

if (!function_exists('pluginApp')) {
    /**
     * Stand-in for Plenty's global DI helper. Production code uses constructor injection; only the Loggable
     * trait calls pluginApp(LoggerFactory::class). Tests bind instances via TestContainer::bind().
     */
    function pluginApp($abstract, $parameters = [])
    {
        return \FleekyTransferBilling\Tests\TestContainer::make($abstract, $parameters);
    }
}
