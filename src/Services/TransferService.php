<?php

namespace FleekyTransferBilling\Services;

use DateTimeImmutable;
use FleekyTransferBilling\Helpers\PeriodHelper;
use FleekyTransferBilling\Helpers\TransferNormalizer;
use FleekyTransferBilling\Models\StopException;
use Plenty\Modules\Order\Contracts\OrderRepositoryContract;
use Plenty\Modules\StockManagement\Stock\Contracts\StockRepositoryContract;

/**
 * Reads orders of the own system, read-only (spec 7.3): transfer orders (type 15), the sales orders of a contact
 * (elastic_sync orders, own UMB orders) and a probe of the stock movements of a warehouse (spec 4 "Wareneingang").
 *
 * Which setFilters() keys take effect is UNVERIFIED (docs/stub-checks.md): every filter is applied again in PHP, and a
 * search that would read more than its page limit stops with ORDER_SEARCH_LIMIT instead of loading every order of the
 * system. Results are cached per run (clearCache()).
 */
class TransferService
{
    const ITEMS_PER_PAGE = 100;
    /** 3000 orders: FL had 384 transfer orders in total on 11.12.2026, AM 168. */
    const MAX_PAGES = 30;
    const CONTACT_MAX_PAGES = 20;
    const STOCK_PROBE_PAGES = 3;
    /** Relations requested explicitly (docs-raw Order.adoc: "dates", "documents", ...); relations and items come by default. */
    const TRANSFER_WITH = ['dates'];
    const CONTACT_WITH = ['documents', 'dates'];

    /** @var OrderRepositoryContract */
    private $orders;
    /** @var StockRepositoryContract */
    private $stock;
    /** @var Unguarded */
    private $unguarded;
    /** @var array */
    private $cache = [];

    public function __construct(OrderRepositoryContract $orders, StockRepositoryContract $stock, Unguarded $unguarded)
    {
        $this->orders = $orders;
        $this->stock = $stock;
        $this->unguarded = $unguarded;
    }

    public function clearCache()
    {
        $this->cache = [];
    }

    /**
     * Transfer orders created in [$from, $to].
     *
     * @return array ['transfers' => normalized transfers, 'info' => search details for the log]
     * @throws StopException ORDER_SEARCH_FAILED or ORDER_SEARCH_LIMIT
     */
    public function transfers(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $cacheKey = 'transfers/' . $from->format('c') . '/' . $to->format('c');
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }
        $filters = [
            'orderType' => TransferNormalizer::ORDER_TYPE_TRANSFER,
            'createdAtFrom' => $from->format('c'),
            'createdAtTo' => $to->format('c'),
        ];
        $search = $this->search($filters, 0, null);
        $transfers = [];
        $foreign = 0;
        $outside = 0;
        $missingRelations = 0;
        foreach ($search['orders'] as $order) {
            if ((int)($order['typeId'] ?? 0) !== TransferNormalizer::ORDER_TYPE_TRANSFER) {
                $foreign++;
                continue;
            }
            $created = PeriodHelper::parseDateTime((string)($order['createdAt'] ?? ''));
            if ($created === null || $created < $from || $created > $to) {
                $outside++;
                continue;
            }
            $transfer = TransferNormalizer::normalize($order);
            if ($transfer['senderWarehouseId'] === null || $transfer['receiverWarehouseId'] === null) {
                $missingRelations++;
            }
            $transfers[] = $transfer;
        }
        $info = $search['info'] + [
            'from' => $from->format('c'), 'to' => $to->format('c'), 'transfers' => count($transfers),
            'otherOrderTypes' => $foreign, 'outsideWindow' => $outside, 'missingWarehouseRelations' => $missingRelations,
        ];
        return $this->cache[$cacheKey] = ['transfers' => $transfers, 'info' => $info];
    }

    /**
     * Sales orders of a contact created from $from on (Douglas live: allOrdersByContact returns IDs descending, so the
     * search stops after the first page that is entirely older).
     *
     * @return array ['orders' => normalized orders, 'info' => ...]
     * @throws StopException ORDER_SEARCH_FAILED or ORDER_SEARCH_LIMIT
     */
    public function contactOrders(int $contactId, DateTimeImmutable $from): array
    {
        $cacheKey = 'contact/' . $contactId . '/' . $from->format('c');
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }
        $search = $this->search([], $contactId, $from);
        $orders = [];
        foreach ($search['orders'] as $order) {
            $created = PeriodHelper::parseDateTime((string)($order['createdAt'] ?? ''));
            if ($created !== null && $created >= $from) {
                $orders[] = TransferNormalizer::normalize($order);
            }
        }
        $info = $search['info'] + ['contactId' => $contactId, 'from' => $from->format('c'), 'ordersFromDate' => count($orders)];
        return $this->cache[$cacheKey] = ['orders' => $orders, 'info' => $info];
    }

    /**
     * Probe of the stock movements of a warehouse (spec 4: how are incoming goods booked in the receiving system?).
     * Never throws: problems are part of the result. Reads at most STOCK_PROBE_PAGES pages.
     */
    public function stockMovements(int $warehouseId, DateTimeImmutable $from, DateTimeImmutable $to): array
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
                        $outcome['info']['filterError'] = self::brief($e);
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
                            $outcome['rows'][] = self::plain($row);
                        }
                        $outcome['info']['pagesRead'] = $page;
                        if ($result->isLastPage()) {
                            break;
                        }
                    }
                    $this->stock->clearFilters();
                } catch (\Throwable $e) {
                    $outcome['error'] = self::brief($e);
                }
                return $outcome;
            }, $outcome);
        } catch (\Throwable $e) {
            $outer = self::brief($e);
        }
        if (!is_array($outcome)) {
            return ['rows' => [], 'info' => [], 'error' => $outer !== null ? $outer : 'processUnguarded did not run'];
        }
        return $outcome;
    }

    /**
     * Runs one paginated order search in Unguarded (the closure catches everything itself, as in the Douglas plugin).
     *
     * @param int $contactId 0: searchOrders() with $filters; otherwise allOrdersByContact() of this contact
     * @param DateTimeImmutable|null $stopBefore stop after a page whose orders were all created before this time
     * @return array ['orders' => plain orders, 'info' => ...]
     * @throws StopException
     */
    private function search(array $filters, int $contactId, $stopBefore): array
    {
        $outcome = null;
        $outer = null;
        try {
            $this->unguarded->run(function () use ($filters, $contactId, $stopBefore, &$outcome) {
                $outcome = ['orders' => [], 'info' => ['filterErrors' => []], 'error' => null, 'limit' => false];
                try {
                    $this->applyFilters($filters, $outcome['info']);
                    $outcome['info']['pages'] = 0;
                    $outcome['info']['complete'] = false;
                    for ($page = 1; $page <= self::MAX_PAGES; $page++) {
                        $result = $contactId > 0
                            ? $this->orders->allOrdersByContact($contactId, $page, self::ITEMS_PER_PAGE, self::CONTACT_WITH)
                            : $this->orders->searchOrders($page, self::ITEMS_PER_PAGE, self::TRANSFER_WITH);
                        $outcome['info']['pages'] = $page;
                        if ($page === 1) {
                            $outcome['info']['totalCount'] = $result->getTotalCount();
                            $outcome['info']['lastPage'] = $result->getLastPage();
                            if ($stopBefore === null && $result->getLastPage() > self::MAX_PAGES) {
                                $outcome['limit'] = true;
                                break;
                            }
                        }
                        $allOlder = true;
                        $count = 0;
                        foreach ($result->getResult() as $order) {
                            $plain = self::plain($order);
                            $outcome['orders'][] = $plain;
                            $count++;
                            $created = PeriodHelper::parseDateTime((string)($plain['createdAt'] ?? ''));
                            if ($created === null || $stopBefore === null || $created >= $stopBefore) {
                                $allOlder = false;
                            }
                        }
                        if ($result->isLastPage() || ($stopBefore !== null && $count > 0 && $allOlder)) {
                            $outcome['info']['complete'] = true;
                            break;
                        }
                        if ($stopBefore !== null && $page >= self::CONTACT_MAX_PAGES) {
                            $outcome['limit'] = true;
                            break;
                        }
                    }
                    if (!$outcome['info']['complete'] && !$outcome['limit']) {
                        $outcome['limit'] = true;
                    }
                    $this->orders->clearFilters();
                } catch (\Throwable $e) {
                    $outcome['error'] = self::brief($e);
                    try {
                        $this->orders->clearFilters();
                    } catch (\Throwable $ignored) {
                        // the search error is the one that counts
                    }
                }
                return $outcome;
            }, $outcome);
        } catch (\Throwable $e) {
            $outer = self::brief($e);
        }
        if (!is_array($outcome)) {
            throw new StopException(StopException::ORDER_SEARCH_FAILED, 'Order search did not run', [
                'error' => $outer !== null ? $outer : 'processUnguarded did not run the search',
            ]);
        }
        if ($outcome['error'] !== null) {
            throw new StopException(StopException::ORDER_SEARCH_FAILED, 'Order search failed', ['error' => $outcome['error'], 'info' => $outcome['info']]);
        }
        if ($outcome['limit']) {
            throw new StopException(StopException::ORDER_SEARCH_LIMIT, 'Order search exceeds its page limit', ['info' => $outcome['info']]);
        }
        return ['orders' => $outcome['orders'], 'info' => $outcome['info']];
    }

    /**
     * setFilters with all keys; if Plenty refuses them, with the order type only, then without filters (the page limit
     * still protects). What was accepted is logged (getFilters, getConditions).
     */
    private function applyFilters(array $filters, array &$info)
    {
        $this->orders->clearFilters();
        if ($filters === []) {
            return;
        }
        $attempts = [$filters, array_intersect_key($filters, ['orderType' => true])];
        foreach ($attempts as $attempt) {
            try {
                $this->orders->setFilters($attempt);
                $info['filtersApplied'] = array_keys($attempt);
                $info['filters'] = $this->orders->getFilters();
                return;
            } catch (\Throwable $e) {
                $info['filterErrors'][] = self::brief($e);
                $this->orders->clearFilters();
            }
        }
        $info['filtersApplied'] = [];
    }

    /**
     * A Plenty model as nested arrays through its JSON form (as OrderService::plainModel in the Douglas plugin).
     *
     * @param mixed $source
     */
    public static function plain($source): array
    {
        if (is_array($source)) {
            return $source;
        }
        if (!is_object($source)) {
            return [];
        }
        $decoded = json_decode((string)json_encode($source, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION), true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function brief(\Throwable $e): string
    {
        return mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 300);
    }
}
