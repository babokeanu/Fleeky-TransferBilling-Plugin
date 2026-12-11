<?php

namespace FleekyTransferBilling\Services;

use Plenty\Modules\StockManagement\Warehouse\Contracts\WarehouseRepositoryContract;
use Plenty\Modules\System\Contracts\WebstoreRepositoryContract;

/**
 * Names of warehouses and clients (Mandanten) for the diagnose log, read-only (spec 4: warehouse names are not readable
 * through the REST permission, read them with the warehouse contract in the plugin; spec 5.5: client of a route).
 *
 * - WarehouseRepositoryContract::findById(int $warehouseId, array $with = []): Warehouse (name, typeId)
 *   (Modules/StockManagement/Warehouse/Contracts/WarehouseRepositoryContract.php:21-24).
 * - WebstoreRepositoryContract::findByPlentyId(int $plentyId): Webstore (id, name, type)
 *   (Modules/System/Contracts/WebstoreRepositoryContract.php:29-31).
 */
class SystemLookup
{
    /** @var WarehouseRepositoryContract */
    private $warehouses;
    /** @var WebstoreRepositoryContract */
    private $webstores;
    /** @var Unguarded */
    private $unguarded;

    public function __construct(WarehouseRepositoryContract $warehouses, WebstoreRepositoryContract $webstores, Unguarded $unguarded)
    {
        $this->warehouses = $warehouses;
        $this->webstores = $webstores;
        $this->unguarded = $unguarded;
    }

    /** @return array id, name, typeId, error */
    public function warehouse(int $warehouseId): array
    {
        $outcome = null;
        $outer = null;
        try {
            $this->unguarded->run(function () use ($warehouseId, &$outcome) {
                try {
                    $outcome = ['value' => TransferService::plain($this->warehouses->findById($warehouseId)), 'error' => null];
                } catch (\Throwable $e) {
                    $outcome = ['value' => [], 'error' => TransferService::brief($e)];
                }
                return $outcome;
            }, $outcome);
        } catch (\Throwable $e) {
            $outer = TransferService::brief($e);
        }
        $outcome = self::settle($outcome, $outer);
        return [
            'id' => $warehouseId,
            'name' => is_string($outcome['value']['name'] ?? null) ? $outcome['value']['name'] : '',
            'typeId' => $outcome['value']['typeId'] ?? null,
            'error' => $outcome['error'],
        ];
    }

    /** @return array plentyId, webstoreId, name, type, error */
    public function client(int $plentyId): array
    {
        $outcome = null;
        $outer = null;
        try {
            $this->unguarded->run(function () use ($plentyId, &$outcome) {
                try {
                    $outcome = ['value' => TransferService::plain($this->webstores->findByPlentyId($plentyId)), 'error' => null];
                } catch (\Throwable $e) {
                    $outcome = ['value' => [], 'error' => TransferService::brief($e)];
                }
                return $outcome;
            }, $outcome);
        } catch (\Throwable $e) {
            $outer = TransferService::brief($e);
        }
        $outcome = self::settle($outcome, $outer);
        $name = is_string($outcome['value']['name'] ?? null) ? $outcome['value']['name'] : '';
        return [
            'plentyId' => $plentyId,
            'webstoreId' => $outcome['value']['id'] ?? null,
            'name' => $name,
            'type' => $outcome['value']['type'] ?? null,
            'error' => $outcome['error'] === null && $name === '' ? 'no client name in the answer' : $outcome['error'],
        ];
    }

    /**
     * @param mixed $outcome
     * @param string|null $outer
     */
    private static function settle($outcome, $outer): array
    {
        if (is_array($outcome) && array_key_exists('error', $outcome) && is_array($outcome['value'] ?? null)) {
            return $outcome;
        }
        return ['value' => [], 'error' => $outer !== null ? $outer : 'processUnguarded did not run'];
    }
}
