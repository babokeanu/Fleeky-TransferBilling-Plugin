<?php

namespace Plenty\Modules\StockManagement\Warehouse\Contracts;

use Plenty\Modules\StockManagement\Warehouse\Models\Warehouse;

/**
 * Test-only replacement: the stub file of plugin-interface beta7 (3893fe67) contains the line `use\Contracts;`
 * (line 10), which PHP 8 runs as an undefined constant, so the interface cannot be loaded locally. Signatures copied
 * verbatim from the stub (lines 21-33); Plenty itself provides the real contract (docs/stub-checks.md).
 */
interface WarehouseRepositoryContract
{
    public function findById(int $warehouseId, array $with = []): Warehouse;

    public function all(array $with = [], array $columns = []): array;
}
