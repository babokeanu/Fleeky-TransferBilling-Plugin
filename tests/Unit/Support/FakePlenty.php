<?php

namespace FleekyTransferBilling\Tests\Unit\Support;

use FleekyTransferBilling\Services\ArchiveService;
use FleekyTransferBilling\Services\BilledRegistry;
use FleekyTransferBilling\Services\CounterpartClient;
use FleekyTransferBilling\Services\DailyCapture;
use FleekyTransferBilling\Services\Notifier;
use FleekyTransferBilling\Services\PluginConfig;
use FleekyTransferBilling\Services\SalesPriceService;
use FleekyTransferBilling\Services\StateStore;
use FleekyTransferBilling\Services\StockProbe;
use FleekyTransferBilling\Services\SystemLookup;
use FleekyTransferBilling\Services\TransferRunner;
use FleekyTransferBilling\Services\TransferService;
use FleekyTransferBilling\Tests\TestContainer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Plenty\Modules\Item\Variation\Contracts\VariationRepositoryContract;
use Plenty\Modules\Item\Variation\Models\Variation;
use Plenty\Modules\Item\VariationSalesPrice\Models\VariationSalesPrice;
use Plenty\Modules\StockManagement\Warehouse\Models\Warehouse;
use Plenty\Modules\System\Models\Webstore;
use Plenty\Modules\Item\VariationSalesPrice\Contracts\VariationSalesPriceRepositoryContract;
use Plenty\Modules\Order\Contracts\OrderRepositoryContract;
use Plenty\Modules\Plugin\Libs\Contracts\LibraryCallContract;
use Plenty\Modules\StockManagement\Stock\Contracts\StockRepositoryContract;
use Plenty\Modules\StockManagement\Warehouse\Contracts\WarehouseRepositoryContract;
use Plenty\Modules\System\Contracts\WebstoreRepositoryContract;
use Plenty\Repositories\Models\PaginatedResult;

/**
 * A Plenty system for runner tests, built from the fixtures: order search (filters without effect, everything is
 * filtered again in PHP), contact orders, variations and prices, warehouses, clients, External SDK (other system), log.
 * Every write method of the order repository fails the test if it is called.
 */
class FakePlenty
{
    /** @var TestCase */
    private $test;
    /** @var string */
    public $system;
    /** @var MemoryStorage */
    public $storage;
    /** @var array[] every log call: [level, identifier, code, context] */
    public $logs = [];
    /** @var array saved configuration values */
    public $config = [];
    /** @var array[] REST transfers of the own system */
    public $transfers;
    /** @var array[] REST orders of the receiving contact */
    public $contactOrders;
    /** @var array */
    public $variations;
    /** @var int[] plentyIds whose client lookup fails */
    public $missingClients = [];
    /** @var array[] REST transfers of the other system (counterpart) */
    public $remoteTransfers = [];
    /** @var array[] lib calls (params) */
    public $libCalls = [];
    /** @var MockObject */
    public $orders;
    /** @var bool allOrdersByContact returns IDs ascending (default descending, as live) */
    public $contactAscending = false;

    public function __construct(TestCase $test, string $system, string $fixtures = '')
    {
        $this->test = $test;
        $this->system = $system;
        $this->storage = new MemoryStorage();
        $dir = $fixtures !== '' ? $fixtures : strtolower($system);
        $this->transfers = Fixtures::rawTransfers($dir);
        $this->contactOrders = Fixtures::rawContactOrders($dir);
        $this->variations = Fixtures::variationData($dir);
        $this->config = ['general.ownSystem' => $system];
    }

    public function runner(): TransferRunner
    {
        $unguarded = Unguard::make();
        $store = new StateStore($this->storage, $unguarded);
        $transfers = new TransferService($this->orderRepository(), $unguarded);
        TestContainer::bind(SystemLookup::class, new SystemLookup($this->warehouseRepository(), $this->webstoreRepository(), $unguarded));
        TestContainer::bind(StockProbe::class, new StockProbe($this->stockRepository(), $unguarded));
        $prices = new SalesPriceService($this->variationRepository(), $this->salesPriceRepository(), $unguarded);
        $archive = new ArchiveService($store);
        return new TransferRunner(
            new PluginConfig(Config::repository($this->test, $this->config)),
            $store,
            $transfers,
            $prices,
            new CounterpartClient($this->library()),
            $archive,
            new DailyCapture($transfers, $prices, $archive, $store),
            new BilledRegistry($store),
            $this->notifier(),
            $unguarded
        );
    }

    /** @return array[] log calls with this code */
    public function logged(string $code): array
    {
        return array_values(array_filter($this->logs, function (array $log) use ($code) {
            return $log[2] === $code;
        }));
    }

    public function clearLogs()
    {
        $this->logs = [];
    }

    private function orderRepository(): MockObject
    {
        $repo = $this->test->getMockBuilder(OrderRepositoryContract::class)->getMock();
        foreach (['create', 'createOrder', 'update', 'updateOrder', 'deleteOrder', 'createMultiOrderByContact'] as $write) {
            $repo->expects(TestCase::never())->method($write);
        }
        $repo->method('getFilters')->willReturn([]);
        $repo->method('searchOrders')->willReturnCallback(function (int $page, int $perPage) {
            return $this->page($this->transfers, $page, $perPage);
        });
        $repo->method('allOrdersByContact')->willReturnCallback(function (int $contactId, int $page, int $perPage) {
            $orders = $this->contactOrders;
            usort($orders, function ($a, $b) {
                return $this->contactAscending ? $a['id'] <=> $b['id'] : $b['id'] <=> $a['id'];
            });
            return $this->page($orders, $page, $perPage);
        });
        $this->orders = $repo;
        return $repo;
    }

    private function page(array $rows, int $page, int $perPage): PaginatedResult
    {
        $result = $this->test->getMockBuilder(PaginatedResult::class)->getMockForAbstractClass();
        $last = max(1, (int)ceil(count($rows) / $perPage));
        $result->method('getResult')->willReturn(array_slice($rows, ($page - 1) * $perPage, $perPage));
        $result->method('getTotalCount')->willReturn(count($rows));
        $result->method('getLastPage')->willReturn($last);
        $result->method('isLastPage')->willReturn($page >= $last);
        return $result;
    }

    private function stockRepository(): MockObject
    {
        $repo = $this->test->getMockBuilder(StockRepositoryContract::class)->getMock();
        foreach (['correctStock', 'bookIncomingItems', 'bookOutgoingItems', 'redistributeStock'] as $write) {
            $repo->expects(TestCase::never())->method($write);
        }
        $repo->method('getFilters')->willReturn(['createdAtFrom' => 'x']);
        $repo->method('listStockMovements')->willReturnCallback(function (int $warehouseId, array $columns, int $page, int $perPage) {
            return $this->page([
                ['id' => 1, 'variationId' => 7921, 'warehouseId' => $warehouseId, 'quantity' => 3, 'reason' => 101, 'createdAt' => '2026-11-20T09:05:00+01:00'],
                ['id' => 2, 'variationId' => 1279, 'warehouseId' => $warehouseId, 'quantity' => -1, 'reason' => 201, 'createdAt' => '2026-11-21T10:00:00+01:00'],
            ], $page, $perPage);
        });
        return $repo;
    }

    private function variationRepository(): MockObject
    {
        $repo = $this->test->getMockBuilder(VariationRepositoryContract::class)->getMock();
        $repo->expects(TestCase::never())->method('update');
        $repo->method('findById')->willReturnCallback(function (int $id) {
            if (!isset($this->variations[(string)$id])) {
                throw new \RuntimeException('variation ' . $id . ' not found');
            }
            $v = $this->variations[(string)$id];
            $model = new class extends Variation {
            };
            $model->id = $id;
            $model->itemId = $v['itemId'];
            $model->number = $v['number'];
            $model->name = $v['name'];
            $model->storageCosts = $v['storageCosts'];
            $model->purchasePrice = $v['purchasePrice'];
            return $model;
        });
        return $repo;
    }

    private function salesPriceRepository(): MockObject
    {
        $repo = $this->test->getMockBuilder(VariationSalesPriceRepositoryContract::class)->getMock();
        $repo->expects(TestCase::never())->method('update');
        $repo->method('show')->willReturnCallback(function (int $salesPriceId, int $variationId) {
            $price = $this->variations[(string)$variationId]['salesPrices'][(string)$salesPriceId] ?? null;
            if ($price === null) {
                throw new \RuntimeException('sales price ' . $salesPriceId . ' not linked to ' . $variationId);
            }
            $model = new class extends VariationSalesPrice {
            };
            $model->variationId = $variationId;
            $model->salesPriceId = $salesPriceId;
            $model->price = $price;
            return $model;
        });
        return $repo;
    }

    private function warehouseRepository(): MockObject
    {
        $repo = $this->test->getMockBuilder(WarehouseRepositoryContract::class)->getMock();
        $repo->method('findById')->willReturnCallback(function (int $id) {
            $model = new class extends Warehouse {
            };
            $model->id = $id;
            $model->name = 'Lager ' . $id;
            $model->typeId = 0;
            return $model;
        });
        return $repo;
    }

    private function webstoreRepository(): MockObject
    {
        $repo = $this->test->getMockBuilder(WebstoreRepositoryContract::class)->getMock();
        $repo->method('findByPlentyId')->willReturnCallback(function (int $plentyId) {
            if (in_array($plentyId, $this->missingClients, true)) {
                throw new \RuntimeException('no webstore for ' . $plentyId);
            }
            $model = new class extends Webstore {
            };
            $model->id = $plentyId % 100;
            $model->name = 'Mandant ' . $plentyId;
            $model->type = 'plentymarkets';
            return $model;
        });
        return $repo;
    }

    private function library(): MockObject
    {
        $lib = $this->test->getMockBuilder(LibraryCallContract::class)->getMock();
        $lib->method('call')->willReturnCallback(function (string $libCall, array $params) {
            $this->libCalls[] = $params;
            if ($libCall !== 'FleekyTransferBilling::plenty_request') {
                return ['ok' => false, 'lib_error' => 'unknown lib'];
            }
            if ($params['action'] === 'login') {
                return $params['password'] === 'lese-pw'
                    ? ['ok' => true, 'status' => 200, 'token' => 'secret-token-123', 'expires_in' => 86400, 'meta' => ['request' => 'POST /rest/login']]
                    : ['ok' => false, 'status' => 401, 'lib_error' => 'http 401', 'meta' => ['request' => 'POST /rest/login']];
            }
            if (($params['token'] ?? '') !== 'secret-token-123') {
                return ['ok' => false, 'status' => 401, 'lib_error' => 'http 401'];
            }
            $query = $params['query'];
            $rows = isset($query['externalOrderId']) ? [] : $this->remoteTransfers;
            return ['ok' => true, 'status' => 200, 'meta' => ['request' => 'GET /rest/orders'], 'body' => [
                'page' => $query['page'], 'totalsCount' => count($rows), 'isLastPage' => true, 'lastPageNumber' => 1, 'entries' => $rows,
            ]];
        });
        return $lib;
    }

    private function notifier(): MockObject
    {
        $notifier = $this->test->getMockBuilder(Notifier::class)->onlyMethods(['report', 'error', 'debug'])->getMock();
        foreach (['report', 'error', 'debug'] as $level) {
            $notifier->method($level)->willReturnCallback(function (string $identifier, string $code, array $context = []) use ($level) {
                $json = json_encode($context);
                if ($json === false || strlen($json) > 38000) {
                    throw new \RuntimeException('log context too large or not encodable: ' . $code . ' ' . strlen((string)$json));
                }
                $this->logs[] = [$level, $identifier, $code, $context];
            });
        }
        return $notifier;
    }
}
