<?php

namespace FleekyTransferBilling\Services;

use DateTimeImmutable;
use Plenty\Modules\StockManagement\Stock\Contracts\StockRepositoryContract;

/**
 * Probe of the stock movements of the brand warehouse, read-only (spec 4 "Wareneingang": how are incoming goods of the
 * partner brand booked in the receiving system?). StockRepositoryContract::listStockMovements(int $warehouseId,
 * array $columns = [], int $page = 1, int $itemsPerPage = 50): PaginatedResult
 * (Modules/StockManagement/Stock/Contracts/StockRepositoryContract.php:100-105).
 *
 * Resolved by the runner only when needed (pluginApp in try/catch): this contract was never used live by the Douglas
 * plugin, and a failure to build it must not stop the diagnosis.
 */
class StockProbe
{
    const ITEMS_PER_PAGE = 100;
    const STOCK_PROBE_PAGES = 3;

    /** @var StockRepositoryContract */
    private $stock;
    /** @var Unguarded */
    private $unguarded;

    public function __construct(StockRepositoryContract $stock, Unguarded $unguarded)
    {
        $this->stock = $stock;
        $this->unguarded = $unguarded;
    }

    /**
     * Probe of the stock movements of a warehouse (spec 4: how are incoming goods booked in the receiving system?).
     * Never throws: problems are part of the result. Reads at most STOCK_PROBE_PAGES pages.
     */
    public function movements(int $warehouseId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $outcome = null;
        $outer = null;
        try {
            $this->unguarded->run(function () use ($warehouseId, $from, $to, &$outcome) {
                $outcome = ['rows' => [], 'info' => ['filterError' => null], 'error' => null];
                try {
                    $this->stock->clearFilters();
                    try {
                        // UNVERIFIED filter keys (REST: createdAtFrom/createdAtTo on stock movements).
                        $this->stock->setFilters(['createdAtFrom' => $from->format('c'), 'createdAtTo' => $to->format('c')]);
                    } catch (\Throwable $e) {
                        $outcome['info']['filterError'] = TransferService::brief($e);
                        $this->stock->clearFilters();
                    }
                    $outcome['info']['filters'] = $this->stock->getFilters();
                    for ($page = 1; $page <= self::STOCK_PROBE_PAGES; $page++) {
                        $result = $this->stock->listStockMovements($warehouseId, [], $page, self::ITEMS_PER_PAGE);
                        if ($page === 1) {
                            $outcome['info']['totalCount'] = $result->getTotalCount();
                            $outcome['info']['lastPage'] = $result->getLastPage();
                        }
                        foreach ($result->getResult() as $row) {
                            $outcome['rows'][] = TransferService::plain($row);
                        }
                        $outcome['info']['pagesRead'] = $page;
                        if ($result->isLastPage()) {
                            break;
                        }
                    }
                    $this->stock->clearFilters();
                } catch (\Throwable $e) {
                    $outcome['error'] = TransferService::brief($e);
                }
                return $outcome;
            }, $outcome);
        } catch (\Throwable $e) {
            $outer = TransferService::brief($e);
        }
        if (!is_array($outcome)) {
            return ['rows' => [], 'info' => [], 'error' => $outer !== null ? $outer : 'processUnguarded did not run'];
        }
        return $outcome;
    }
}
