<?php

namespace FleekyTransferBilling\Services;

use DateTimeImmutable;
use FleekyTransferBilling\Helpers\ArchiveBuilder;
use FleekyTransferBilling\Helpers\Checksum;
use FleekyTransferBilling\Helpers\ConfigValue;
use FleekyTransferBilling\Helpers\CorrectionCalculator;
use FleekyTransferBilling\Helpers\CounterpartMatcher;
use FleekyTransferBilling\Helpers\ElasticSyncCheck;
use FleekyTransferBilling\Helpers\Mode;
use FleekyTransferBilling\Helpers\MoneyFormatter;
use FleekyTransferBilling\Helpers\PeriodHelper;
use FleekyTransferBilling\Helpers\PositionText;
use FleekyTransferBilling\Helpers\SystemDefaults;
use FleekyTransferBilling\Helpers\TransferClassifier;
use FleekyTransferBilling\Helpers\TransferNormalizer;
use FleekyTransferBilling\Helpers\TransferPricing;
use FleekyTransferBilling\Helpers\WriteGate;
use FleekyTransferBilling\Models\GlobalSettings;
use FleekyTransferBilling\Models\RouteSettings;
use FleekyTransferBilling\Models\RunState;
use FleekyTransferBilling\Models\StopException;

/**
 * The run (pattern BillingRunner of the Douglas plugin, spec 7.0). v0.1: diagnosis, read-only towards Plenty.
 *
 * Every cron tick (hourly): lock-free pre-check, then under the lock
 *  1. the daily capture, once per day (spec 5.1);
 *  2. on the run days (execution day from 06:00 and the two days after) or with a new run token: per active route the
 *     diagnosis of the performance month (previous month or "Leistungsmonat erzwingen"): transfers, prices, totals,
 *     ZERO_PRICE, elastic_sync, archive (write-once), write gate (always MODE_DIAGNOSE in v0.1);
 *  3. once per run with a month: the cross-check with the other system (REST, read-only) and the stock movement probe.
 * Nothing in Plenty is created or changed; only the plugin storage is written (under diagnose/ and state/).
 */
class TransferRunner
{
    const PLUGIN_VERSION = '0.1.0';

    const TRIGGER_SCHEDULE = 'schedule';
    const TRIGGER_MANUAL = 'manual';

    const RESULT_OK = 'ok';
    const RESULT_STOP = 'stop';
    const RESULT_ERROR = 'error';
    const RESULT_DEFERRED = 'deferred';

    /** Runs stop starting new work after 40 minutes (Douglas plugin). */
    const RUN_BUDGET_SECONDS = 2400;
    const HEARTBEAT_TICKS = 48;
    /** Lines per diagnoseLines log entry (entries up to about 38 KB arrive in full, Douglas T1-07). */
    const LINES_PER_LOG = 25;
    /** List entries kept in one log field. */
    const LOG_LIST_LIMIT = 40;
    /** The transfer search window reaches this many days beyond the month (booking date vs. createdAt). */
    const WINDOW_MARGIN_DAYS = 2;

    /** @var PluginConfig */
    private $config;
    /** @var StateStore */
    private $store;
    /** @var TransferService */
    private $transfers;
    /** @var SalesPriceService */
    private $prices;
    /** @var SystemLookup|null resolved on first use (lookup()) */
    private $lookup;
    /** @var string[] why SystemLookup or StockProbe could not be built (key lookup|stock) */
    private $lazyErrors = [];
    /** @var CounterpartClient */
    private $counterpart;
    /** @var ArchiveService */
    private $archive;
    /** @var DailyCapture */
    private $capture;
    /** @var BilledRegistry */
    private $billed;
    /** @var Notifier */
    private $notifier;
    /** @var Unguarded */
    private $unguarded;
    /** @var array plentyId => client lookup of this run */
    private $clients = [];
    /** @var bool this run lost its lock to another run (keepLock) */
    private $lockLost = false;

    public function __construct(
        PluginConfig $config,
        StateStore $store,
        TransferService $transfers,
        SalesPriceService $prices,
        CounterpartClient $counterpart,
        ArchiveService $archive,
        DailyCapture $capture,
        BilledRegistry $billed,
        Notifier $notifier,
        Unguarded $unguarded
    ) {
        $this->config = $config;
        $this->store = $store;
        $this->transfers = $transfers;
        $this->prices = $prices;
        $this->counterpart = $counterpart;
        $this->archive = $archive;
        $this->capture = $capture;
        $this->billed = $billed;
        $this->notifier = $notifier;
        $this->unguarded = $unguarded;
    }

    /**
     * @return array results of the run (for tests and runFinished)
     */
    public function run(DateTimeImmutable $now): array
    {
        $startedAt = microtime(true);
        $this->transfers->clearCache();
        $this->prices->clearCache();
        $this->counterpart->reset();
        $this->clients = [];
        $this->lookup = null;
        $this->lazyErrors = [];
        $now = $now->setTimezone(PeriodHelper::timezone());
        $today = $now->format('Y-m-d');
        $global = $this->config->globalSettings();

        try {
            $globalState = $this->store->loadGlobal();
        } catch (\Throwable $e) {
            // Invalid JSON (review 2): it only holds markers (run token, capture day, throttles), so a copy is kept and it
            // starts anew; a storage error skips the run (fail closed), reported once per day.
            $copy = $this->store->quarantine(StateStore::GLOBAL_KEY, $now);
            if ($copy === null) {
                $this->reportOncePerDay($today, Notifier::STATE_ERROR, ['key' => StateStore::GLOBAL_KEY, 'message' => $e->getMessage(), 'action' => 'run skipped']);
                return ['skipped' => 'GLOBAL_STATE_UNREADABLE'];
            }
            $this->notifier->error('Run', Notifier::STATE_ERROR, ['key' => StateStore::GLOBAL_KEY, 'message' => $e->getMessage(), 'action' => 'started anew, copy ' . $copy]);
            // The configured run token counts as consumed, so the reset alone never starts a manual run.
            $globalState = ['lastRunToken' => $global->runToken, 'lastRunTokenAt' => $now->format('c'), 'resetAt' => $now->format('c')];
        }
        $newToken = $global->runToken !== '' && ($globalState['lastRunToken'] ?? null) !== $global->runToken;
        $trigger = $newToken ? self::TRIGGER_MANUAL : self::TRIGGER_SCHEDULE;
        $this->heartbeat($now, $global, $newToken);

        if ($global->ownSystem === '') {
            if ($newToken || ($globalState['lastConfigStopDay'] ?? null) !== $today) {
                $globalState['lastConfigStopDay'] = $today;
                if ($newToken) {
                    $globalState['lastRunToken'] = $global->runToken;
                    $globalState['lastRunTokenAt'] = $now->format('c');
                }
                $this->saveGlobal($globalState);
                $this->notifier->stop('Run', StopException::CONFIG_INCOMPLETE, [
                    'field' => 'general.ownSystem', 'message' => 'Eigenes System (FL oder AM) ist nicht gewählt / own system not set',
                ]);
            }
            return ['stop' => StopException::CONFIG_INCOMPLETE];
        }

        $period = $this->resolvePeriod($global, $now, $trigger, $globalState);
        if ($period === false) {
            return ['stop' => StopException::CONFIG_INVALID];
        }
        $routes = $this->config->routes($global);
        $active = array_filter($routes, function (RouteSettings $route) {
            return $route->active;
        });
        $captureDue = ($globalState['lastCaptureDay'] ?? null) !== $today;
        $due = [];
        if ($period !== null) {
            foreach ($active as $route) {
                if ($this->isDue($global, $route, $period, $now, $trigger, $globalState)) {
                    $due[$route->code] = $route;
                }
            }
        }
        if (!$captureDue && $due === [] && !$newToken) {
            $this->notifier->debug('Run', Notifier::TICK, ['now' => $now->format('c'), 'period' => $period, 'trigger' => $trigger]);
            return [];
        }

        if (!$this->store->acquireLock($now)) {
            $this->notifier->report('Run', Notifier::RUN_LOCKED, ['now' => $now->format('c'), 'period' => $period, 'trigger' => $trigger]);
            return ['skipped' => 'LOCKED'];
        }

        $results = [];
        $this->lockLost = false;
        try {
            // Read again under the lock (review 2): another run may have consumed the token or done the capture meanwhile.
            try {
                $fresh = $this->store->loadGlobal();
                if ($newToken && ($fresh['lastRunToken'] ?? null) === $global->runToken) {
                    return ['skipped' => 'TOKEN_TAKEN'];
                }
                $globalState = $fresh;
                $captureDue = ($globalState['lastCaptureDay'] ?? null) !== $today;
            } catch (\Throwable $e) {
                // keep the state read before the lock
            }
            if ($this->store->lockProblem() !== null) {
                $this->notifier->error('Run', Notifier::STATE_ERROR, ['key' => StateStore::LOCK_KEY, 'message' => $this->store->lockProblem(), 'action' => 'lock overwritten']);
            }
            if ($newToken) {
                $globalState['lastRunToken'] = $global->runToken;
                $globalState['lastRunTokenAt'] = $now->format('c');
                if (!$this->saveGlobal($globalState)) {
                    return ['skipped' => 'TOKEN_NOT_SAVED'];
                }
                $this->notifier->report('Run', Notifier::MANUAL_RUN, ['token' => $global->runToken, 'period' => $period, 'now' => $now->format('c')]);
            }
            $this->notifier->report('Run', Notifier::RUN_STARTED, [
                'version' => self::PLUGIN_VERSION,
                'ownSystem' => $global->ownSystem,
                'period' => $period,
                'trigger' => $trigger,
                'globalMode' => $global->mode,
                'supportedMode' => Mode::MAX_SUPPORTED,
                'captureDue' => $captureDue,
                'dueRoutes' => array_keys($due),
                'routes' => array_values(array_map(function (RouteSettings $route) {
                    return $route->toLogArray();
                }, array_filter($routes, function (RouteSettings $route) {
                    return $route->code !== '';
                }))),
                'config' => $global->toLogArray(),
                'configRaw' => $this->config->rawSamples(),
                'pluginSetId' => self::pluginSetIdOrNull(),
                'storage' => $this->store->selfCheck($now),
                'sha256SelfTest' => Checksum::selfTest(),
            ]);
            if (!empty($global->problems)) {
                $this->notifier->report('Run', Notifier::CONFIG_WARNING, ['problems' => $global->problems]);
            }
            $this->systemInfo($global, $active);

            if ($captureDue) {
                // Marked before the work, like a route attempt (review 2): a crash must not repeat the capture every hour.
                $globalState['lastCaptureDay'] = $today;
                if ($this->saveGlobal($globalState) && $this->keepLock($now, $startedAt)) {
                    $results['capture'] = $this->runCapture($global, $active, $now);
                }
            }

            foreach ($due as $code => $route) {
                if (microtime(true) - $startedAt > self::RUN_BUDGET_SECONDS) {
                    $results[$code] = ['result' => self::RESULT_DEFERRED, 'code' => 'RUN_BUDGET'];
                    continue;
                }
                if (!$this->keepLock($now, $startedAt)) {
                    $results[$code] = ['result' => self::RESULT_ERROR, 'code' => 'LOCK_LOST'];
                    break;
                }
                $results[$code] = $this->runRoute($global, $route, $period, $now, $trigger, $globalState);
            }
            if ($period !== null && ($due !== [] || $newToken) && microtime(true) - $startedAt <= self::RUN_BUDGET_SECONDS
                && $this->keepLock($now, $startedAt)) {
                $results['counterpart'] = $this->runCounterpart($global, $period, $now);
            }
            if (!$this->lockLost) {
                $this->saveGlobal($globalState);
            }

            $this->notifier->report('Run', Notifier::RUN_FINISHED, [
                'period' => $period,
                'trigger' => $trigger,
                'results' => $results,
                'seconds' => (int)round(microtime(true) - $startedAt),
                'unguarded' => $this->unguarded->observations(),
                'counterpartCalls' => $this->counterpart->observations()['calls'],
            ]);
        } finally {
            try {
                $this->store->releaseLock();
            } catch (\Throwable $e) {
                $this->notifier->error('Run', Notifier::STATE_ERROR, ['key' => StateStore::LOCK_KEY, 'message' => $e->getMessage(), 'action' => 'release']);
            }
        }
        return $results;
    }

    /**
     * The diagnosis of one route and month. Throws StopException for search errors; all other STOP reasons are
     * collected in 'stops' (spec 5: every deviation is listed, nothing is created).
     */
    public function diagnose(GlobalSettings $global, RouteSettings $route, string $period, DateTimeImmutable $now, string $root, bool $orderCreated): array
    {
        $zone = PeriodHelper::timezone();
        $start = PeriodHelper::cycleStart($period);
        $end = PeriodHelper::cycleEnd($period);
        $fullRegistry = $this->billed->load($root, $global->ownSystem);
        // Never billed again: any transfer in the registry, whichever month billed it (spec 5.8.1, verification 11.12.2026).
        $billedIds = BilledRegistry::billedIds($fullRegistry, $route->code);
        // Corrections only for transfers billed before this month.
        $registry = self::registryBefore($fullRegistry, $route->code, $period);
        // The window reaches back to the cutoff and to the earliest billed month of the route, so every billed transfer
        // that still exists is found: a billed transfer missing from a complete search is deleted (spec 5.8).
        $earliest = $start;
        $billFromStart = date_create($route->billFrom . ' 00:00:00', $zone);
        if ($billFromStart !== false && $billFromStart < $earliest) {
            $earliest = DateTimeImmutable::createFromMutable($billFromStart);
        }
        foreach ($registry['transfers'] as $entry) {
            $billedPeriod = (string)($entry['period'] ?? '');
            if (PeriodHelper::isValid($billedPeriod) && PeriodHelper::cycleStart($billedPeriod) < $earliest) {
                $earliest = PeriodHelper::cycleStart($billedPeriod);
            }
        }
        $windowStart = $earliest->modify('-' . self::WINDOW_MARGIN_DAYS . ' days');
        $windowEnd = $end->modify('+' . self::WINDOW_MARGIN_DAYS . ' days');
        if ($windowEnd > $now) {
            $windowEnd = $now;
        }

        $search = $this->transfers->transfers($windowStart, $windowEnd);
        $pairs = $this->routePairs($global);
        $selection = TransferClassifier::select($search['transfers'], $pairs, $route->code, $period, $global->minStatusHundredths, $route->billFrom, $billedIds, $global->cancelledStatuses);
        $overview = TransferClassifier::overview($search['transfers'], $pairs, $period);

        $current = [];
        foreach ($search['transfers'] as $transfer) {
            $current[(int)$transfer['id']] = $transfer;
        }
        $billedCurrent = [];
        foreach (BilledRegistry::billedIds($registry, $route->code) as $billedId) {
            $billedCurrent[$billedId] = $current[$billedId] ?? null;
        }
        $corrections = CorrectionCalculator::corrections($registry, $billedCurrent, $route->code, $global->cancelledStatuses, [
            'senderWarehouseId' => $route->senderWarehouseId, 'receiverWarehouseId' => $route->receiverWarehouseId,
        ]);

        $variationIds = [];
        foreach ($corrections['newVariations'] as $new) {
            $variationIds[(int)$new['variationId']] = true;
        }
        foreach (array_merge(array_column($selection['bill'], 'transfer'), $selection['monthAll']) as $transfer) {
            foreach ($transfer['items'] as $item) {
                if ((int)$item['typeId'] === TransferNormalizer::ITEM_TYPE_VARIATION) {
                    $variationIds[(int)$item['variationId']] = true;
                }
            }
        }
        $variationIds = array_keys($variationIds);
        sort($variationIds);
        $variations = [];
        foreach ($variationIds as $variationId) {
            $variations[$variationId] = $this->prices->variation($variationId);
        }
        $runDay = $this->prices->prices($variationIds, (int)$route->salesPriceId, $global->compareSalesPriceIds);
        $captureIndexError = null;
        try {
            $index = $this->store->loadJson(StateStore::captureIndexKey($root, $global->ownSystem));
        } catch (\Throwable $e) {
            // Normally repaired by the capture of this run (DailyCapture); still unreadable here: never price silently
            // with run-day prices (STOP STATE_UNREADABLE below).
            $index = null;
            $captureIndexError = $e->getMessage();
        }
        $captured = DailyCapture::capturedPrices(is_array($index) ? $index : []);

        $bill = ArchiveBuilder::buildLines($selection['bill'], $variations, $captured, $runDay, $global->salesPriceGross, $global->taxPercent, $global->discountPercent);
        $monthAll = ArchiveBuilder::buildLines(array_map(function (array $transfer) {
            return ['transfer' => $transfer, 'kind' => TransferClassifier::KIND_TRANSFER];
        }, $selection['monthAll']), $variations, $captured, $runDay, $global->salesPriceGross, $global->taxPercent, $global->discountPercent);

        $added = ArchiveBuilder::priceNewPositions($corrections['newVariations'], $current, $variations, $captured, $runDay, $global->salesPriceGross, $global->taxPercent, $global->discountPercent);
        $lines = array_merge($bill['lines'], $corrections['lines'], $added['lines']);
        $totals = ArchiveBuilder::totals($lines, $global->taxPercent);
        $monthTotals = ArchiveBuilder::totals($monthAll['lines'], $global->taxPercent);

        $contact = $this->transfers->contactOrders((int)$route->contactId, $windowStart);
        $bookingDays = [];
        $routeTransfers = [];
        foreach ($search['transfers'] as $transfer) {
            $bookingDays[(int)$transfer['id']] = TransferNormalizer::bookingDay($transfer);
            if (TransferClassifier::classify($transfer, $pairs)['route'] === $route->code) {
                $routeTransfers[(int)$transfer['id']] = true;
            }
        }
        $overlap = array_values(array_filter(ElasticSyncCheck::overlap($contact['orders'], $bookingDays, $route->billFrom), function (array $entry) use ($routeTransfers) {
            return $entry['transferId'] === null || isset($routeTransfers[$entry['transferId']]) || $entry['dayBasis'] === 'orderCreatedAt';
        }));
        // All transfers the month would bill, also those whose positions all failed pricing (ZERO_PRICE): a transfer is
        // double-billed regardless of whether we could price it (live 12/2026: Wax Oil 451825, price 0, invoiced by
        // elastic_sync).
        $billTransferIds = array_map(function (array $entry) {
            return (int)$entry['transfer']['id'];
        }, $selection['bill']);
        $double = ElasticSyncCheck::doubleBilling($contact['orders'], $billTransferIds);
        $comparison = ElasticSyncCheck::comparison($contact['orders'], $monthAll['lines']);
        $externalId = PositionText::externalOrderId($route->code, $period);
        $existing = [];
        foreach ($contact['orders'] as $order) {
            if (trim((string)($order['properties'][ElasticSyncCheck::PROPERTY_EXTERNAL_ORDER_ID] ?? '')) === $externalId) {
                $existing[] = ['orderId' => $order['id'], 'status' => $order['statusId'], 'invoice' => ElasticSyncCheck::invoiceState($order)];
            }
        }
        $client = $this->client((int)$route->plentyId);

        $stops = [];
        $correctionItemTypes = array_values(array_filter($corrections['invalid'], function (array $entry) {
            return $entry['problem'] === 'itemType';
        }));
        $correctionQuantities = array_values(array_filter($corrections['invalid'], function (array $entry) {
            return $entry['problem'] === 'quantity';
        }));
        if ($bill['unexpectedItems'] !== [] || $correctionItemTypes !== []) {
            $stops[StopException::UNEXPECTED_ITEM_TYPE] = ['items' => $bill['unexpectedItems'], 'billedTransfers' => $correctionItemTypes];
        }
        if ($bill['invalidQuantities'] !== [] || $correctionQuantities !== []) {
            $stops[StopException::INVALID_QUANTITY] = ['items' => $bill['invalidQuantities'], 'billedTransfers' => $correctionQuantities];
        }
        $zeroPrice = array_merge($bill['zeroPrice'], $added['zeroPrice']);
        if ($zeroPrice !== []) {
            $stops[StopException::ZERO_PRICE] = ['variations' => $zeroPrice, 'salesPriceId' => $route->salesPriceId];
        }
        if ($double !== []) {
            $stops[StopException::DOUBLE_BILLING] = ['orders' => $double];
        }
        if ($totals['netCents'] < 0) {
            $stops[StopException::NEGATIVE_TOTAL] = ['netCents' => $totals['netCents']];
        }
        if ($existing !== [] && !$orderCreated) {
            $stops[StopException::ORDER_EXISTS_EXTERNAL] = ['externalOrderId' => $externalId, 'orders' => $existing];
        }
        if ($client['error'] !== null) {
            $stops[StopException::CLIENT_NOT_READY] = ['plentyId' => $route->plentyId, 'error' => $client['error']];
        }
        if ($captureIndexError !== null) {
            $stops[StopException::STATE_UNREADABLE] = ['key' => StateStore::captureIndexKey($root, $global->ownSystem), 'message' => $captureIndexError];
        }
        if ($corrections['incomplete'] !== []) {
            $stops[StopException::TRANSFER_DATA_MISSING] = ['billedTransfers' => $corrections['incomplete']];
        }
        if ($stops !== []) {
            $verdict = WriteGate::VERDICT_STOP_VALUE;
        } elseif ($totals['netCents'] === 0) {
            $verdict = WriteGate::VERDICT_NOTHING;
        } else {
            $verdict = WriteGate::VERDICT_READY;
        }

        return [
            'route' => $route->code,
            'period' => $period,
            'window' => ['from' => $windowStart->format('c'), 'to' => $windowEnd->format('c')],
            'search' => $search['info'],
            'contactSearch' => $contact['info'],
            'selection' => $selection,
            'overview' => $overview,
            'lines' => $lines,
            'bill' => $bill,
            'corrections' => [
                'checked' => $corrections['checked'], 'unchanged' => $corrections['unchanged'], 'deleted' => $corrections['deleted'],
                'moved' => $corrections['moved'], 'newPositions' => count($added['lines']), 'invalid' => $corrections['invalid'],
            ],
            'totals' => $totals,
            'monthAll' => $monthAll,
            'monthTotals' => $monthTotals,
            'runDayPrices' => $runDay,
            'variations' => $variations,
            'capturedPrices' => count($captured),
            'captureIndexError' => $captureIndexError,
            'elasticOverlap' => $overlap,
            'elasticComparison' => $comparison,
            'doubleBilling' => $double,
            'existingOrders' => $existing,
            'externalOrderId' => $externalId,
            'client' => $client,
            'stops' => $stops,
            'verdict' => $verdict,
        ];
    }

    /**
     * The billed registry restricted to transfers billed before $period (a month only corrects earlier invoices).
     */
    public static function registryBefore(array $registry, string $route, string $period): array
    {
        $kept = [];
        foreach ($registry['transfers'] ?? [] as $transferId => $entry) {
            if (is_array($entry) && ($entry['route'] ?? null) === $route && strcmp((string)($entry['period'] ?? ''), $period) < 0) {
                $kept[$transferId] = $entry;
            }
        }
        return ['transfers' => $kept];
    }

    /**
     * @return string|false|null the month, null if no scheduled month is due today, false for an invalid forced month
     */
    private function resolvePeriod(GlobalSettings $global, DateTimeImmutable $now, string $trigger, array &$globalState)
    {
        if ($trigger === self::TRIGGER_SCHEDULE) {
            return PeriodHelper::resolvePeriod($now, $global->executionDay, '');
        }
        if ($global->forcePeriod === '') {
            return PeriodHelper::previousPeriod($now);
        }
        try {
            return PeriodHelper::resolvePeriod($now, $global->executionDay, $global->forcePeriod);
        } catch (\InvalidArgumentException $e) {
            // Reported once: the token is consumed so the error does not repeat every hour.
            $globalState['lastRunToken'] = $global->runToken;
            $globalState['lastRunTokenAt'] = $now->format('c');
            $this->saveGlobal($globalState);
            $this->notifier->stop('Run', StopException::CONFIG_INVALID, [
                'field' => 'general.forcePeriod', 'value' => $global->forcePeriod, 'message' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Manual runs diagnose every active route; scheduled runs each active route once per run day. A route whose state is
     * unreadable is reported once per day.
     */
    private function isDue(GlobalSettings $global, RouteSettings $route, string $period, DateTimeImmutable $now, string $trigger, array $globalState): bool
    {
        if ($trigger === self::TRIGGER_MANUAL) {
            return true;
        }
        $today = $now->format('Y-m-d');
        if (($globalState['stateErrors'][$route->code . '/' . $period] ?? null) === $today
            || ($globalState['configStops'][$route->code . '/' . $period] ?? null) === $today) {
            return false;
        }
        try {
            $root = Mode::storageRoot(Mode::effective($global->mode, $route->mode));
            return !$this->store->load($root, $route->code, $period)->wasAttemptedOn($today, PeriodHelper::timezone());
        } catch (\Throwable $e) {
            return true;
        }
    }

    private function runRoute(GlobalSettings $global, RouteSettings $route, string $period, DateTimeImmutable $now, string $trigger, array &$globalState): array
    {
        $id = Notifier::identifier($route->code, $period);
        if (!empty($route->problems)) {
            // Reported once per day (review 2): there is no state attempt that would throttle it.
            $globalState['configStops'][$route->code . '/' . $period] = $now->format('Y-m-d');
            $this->notifier->stop($id, StopException::CONFIG_INVALID, ['route' => $route->toLogArray()]);
            return ['result' => self::RESULT_STOP, 'code' => StopException::CONFIG_INVALID];
        }
        $configured = Mode::effective($global->mode, $route->mode);
        $mode = Mode::capToSupported($configured);
        if ($configured !== $mode) {
            $this->notifier->report($id, Notifier::MODE_CAPPED, ['configured' => $configured, 'executed' => $mode, 'version' => self::PLUGIN_VERSION]);
        }
        $root = Mode::storageRoot($mode);
        try {
            $state = $this->store->load($root, $route->code, $period);
        } catch (\Throwable $e) {
            $globalState['stateErrors'][$route->code . '/' . $period] = $now->format('Y-m-d');
            $this->notifier->stop($id, StopException::STATE_UNREADABLE, ['key' => StateStore::stateKey($root, $route->code, $period), 'message' => $e->getMessage()]);
            return ['result' => self::RESULT_STOP, 'code' => StopException::STATE_UNREADABLE];
        }
        $attempt = $state->startAttempt($now, $trigger, $mode);
        try {
            $this->store->save($root, $state);
        } catch (\Throwable $e) {
            $globalState['stateErrors'][$route->code . '/' . $period] = $now->format('Y-m-d');
            $this->notifier->stop($id, StopException::STATE_UNWRITABLE, ['key' => StateStore::stateKey($root, $route->code, $period), 'message' => $e->getMessage()]);
            return ['result' => self::RESULT_STOP, 'code' => StopException::STATE_UNWRITABLE];
        }

        $result = ['result' => self::RESULT_ERROR];
        try {
            $d = $this->diagnose($global, $route, $period, $now, $root, $state->hasStep(RunState::STEP_ORDER_CREATED));
            $archive = $this->storeArchive($global, $route, $period, $now, $root, $mode, $d, $state);
            $gate = WriteGate::decide($configured, $d['verdict'], $state->hasStep(RunState::STEP_ORDER_CREATED), $global->testContactId);
            $this->logDiagnosis($id, $global, $route, $period, $mode, $configured, $trigger, $d, $archive, $gate);
            foreach ($d['stops'] as $code => $context) {
                $this->notifier->stop($id, $code, self::limitLists($context));
            }
            $state->setLastDiagnosis([
                'at' => $now->format('c'), 'verdict' => $d['verdict'], 'stops' => array_keys($d['stops']),
                'netCents' => $d['totals']['netCents'], 'transfers' => $d['totals']['transferCount'],
                'monthNetCents' => $d['monthTotals']['netCents'], 'monthTransfers' => $d['monthTotals']['transferCount'],
                'archive' => $archive['csvFile'] ?? null, 'gate' => $gate['reason'],
            ]);
            $stopCodes = array_keys($d['stops']);
            $result = [
                'result' => $stopCodes === [] ? self::RESULT_OK : self::RESULT_STOP,
                'verdict' => $d['verdict'],
                'stops' => $stopCodes,
                'netCents' => $d['totals']['netCents'],
                'monthNetCents' => $d['monthTotals']['netCents'],
            ];
            $state->finishAttempt($attempt, $result['result'], implode(',', $stopCodes), ['verdict' => $d['verdict']]);
        } catch (StopException $stop) {
            $this->notifier->stopFromException($id, $stop);
            $state->finishAttempt($attempt, RunState::RESULT_STOP, $stop->stopCode());
            $result = ['result' => self::RESULT_STOP, 'code' => $stop->stopCode()];
        } catch (\Throwable $e) {
            $this->notifier->error($id, Notifier::UNEXPECTED_ERROR, self::errorContext('route', $e));
            $state->finishAttempt($attempt, RunState::RESULT_ERROR, get_class($e));
        }
        try {
            $this->store->save($root, $state);
        } catch (\Throwable $e) {
            $this->notifier->error($id, Notifier::STATE_ERROR, ['key' => StateStore::stateKey($root, $route->code, $period), 'message' => $e->getMessage(), 'action' => 'save after diagnosis']);
        }
        return $result;
    }

    /**
     * Writes the archive (write-once, spec 5.4) and records it in the state. A storage error adds ARCHIVE_UNWRITABLE.
     */
    private function storeArchive(GlobalSettings $global, RouteSettings $route, string $period, DateTimeImmutable $now, string $root, string $mode, array &$d, RunState $state): array
    {
        $system = SystemDefaults::system($global->ownSystem);
        $meta = [
            'system' => $global->ownSystem,
            'company' => $route->issuer,
            'counterCompany' => $route->recipient,
            'route' => $route->code,
            'period' => $period,
            'mode' => $mode,
            'pluginVersion' => self::PLUGIN_VERSION,
            'createdAt' => $now->format('c'),
            'clientPlentyId' => $route->plentyId,
            'systemPlentyId' => $system['plentyId'],
            'taxPercent' => $global->taxPercent,
            'discountPercent' => $global->discountPercent,
            'salesPriceId' => $route->salesPriceId,
            'verdict' => $d['verdict'],
            'stops' => array_keys($d['stops']),
        ];
        if (!Checksum::selfTest()) {
            $d['stops'][StopException::CHECKSUM_UNAVAILABLE] = ['message' => 'hash(sha256) failed its self test'];
            $d['verdict'] = WriteGate::VERDICT_STOP_VALUE;
            return [];
        }
        try {
            $stored = $this->archive->storeMonthly($root, $meta, $d['lines'], $global->taxPercent);
        } catch (\Throwable $e) {
            $d['stops'][StopException::ARCHIVE_UNWRITABLE] = ['message' => $e->getMessage()];
            $d['verdict'] = WriteGate::VERDICT_STOP_VALUE;
            return [];
        }
        if ($stored['written']) {
            $state->recordArchive([
                'at' => $now->format('c'), 'version' => $stored['version'], 'csvFile' => $stored['csvFile'],
                'csvKey' => $stored['csvKey'], 'jsonKey' => $stored['jsonKey'], 'csvSha256' => $stored['csvSha256'],
                'rawHash' => $stored['rawHash'], 'reason' => $stored['reason'], 'netCents' => $stored['totals']['netCents'] ?? null,
            ]);
        }
        return $stored;
    }

    private function logDiagnosis(string $id, GlobalSettings $global, RouteSettings $route, string $period, string $mode, string $configured, string $trigger, array $d, array $archive, array $gate)
    {
        $sha = (string)($archive['csvSha256'] ?? '');
        $file = (string)($archive['csvFile'] ?? '');
        $itemName = $file === '' ? null : PositionText::itemName($route->label, $period, $d['totals']['transferCount'], $file, $sha);
        $test = Mode::capToSupported($configured) === Mode::TEST;
        $this->notifier->report($id, Notifier::DIAGNOSE_TRANSFERS, [
            'window' => $d['window'],
            'search' => $d['search'],
            'overview' => [
                'counts' => $d['overview']['counts'],
                'byRoute' => $d['overview']['byRoute'],
                'inbound' => self::limit(array_map(function (array $t) {
                    return ['id' => $t['id'], 'route' => $t['route'], 'from' => $t['senderWarehouseId'], 'to' => $t['receiverWarehouseId'], 'status' => $t['statusId'], 'bookingDay' => TransferNormalizer::bookingDay($t)];
                }, $d['overview']['inbound'])),
                'unmatchedTransfer' => self::limit($d['overview']['unmatched']),
            ],
            'billTransfers' => array_map(function (array $entry) {
                return ['id' => $entry['transfer']['id'], 'kind' => $entry['kind']];
            }, $d['selection']['bill']),
            'monthTransfers' => array_column($d['selection']['monthAll'], 'id'),
            'beforeCutoff' => $d['selection']['beforeCutoff'],
            'alreadyBilled' => $d['selection']['alreadyBilled'],
            'statusPending' => $d['selection']['statusPending'],
            'cancelled' => $d['selection']['cancelled'],
            'bookingDateConflicts' => $d['selection']['bookingConflicts'],
            'noBookingDate' => $d['selection']['noBookingDate'],
            'bookingDates' => array_map(function (array $transfer) {
                return ['id' => $transfer['id'], 'date11' => $transfer['dates'][TransferNormalizer::DATE_TYPE_BOOKING] ?? null, 'createdAt' => $transfer['createdAt'], 'source' => $transfer['bookingDateSource']];
            }, $d['selection']['monthAll']),
        ]);

        $chunks = array_chunk(array_merge(
            array_map(function (array $line) {
                return ['set' => 'bill'] + $line;
            }, $d['lines']),
            array_map(function (array $line) {
                return ['set' => 'month'] + $line;
            }, $d['monthAll']['lines'])
        ), self::LINES_PER_LOG);
        foreach ($chunks as $index => $chunk) {
            $this->notifier->report($id, Notifier::DIAGNOSE_LINES, [
                'part' => ($index + 1) . '/' . count($chunks),
                'lines' => array_map(function (array $line) use ($d) {
                    return self::logLine($line, $d['runDayPrices'][$line['variationId']] ?? []);
                }, $chunk),
            ]);
        }

        $comparisonLines = [];
        foreach ($d['elasticComparison'] as $row) {
            foreach ($row['lines'] as $line) {
                $comparisonLines[] = ['transfer' => $row['transferId'], 'variation' => $line['variationId'], 'qty' => $line['quantity'],
                    'ourUnit' => TransferPricing::plainTT((int)$line['ourUnitTT']),
                    'elasticUnit' => $line['elasticUnitTT'] === null ? null : TransferPricing::plainTT((int)$line['elasticUnitTT']),
                    'equal' => $line['equal']];
            }
        }
        $lineParts = array_chunk($comparisonLines, self::LINES_PER_LOG * 2);
        $this->notifier->report($id, Notifier::ELASTIC_SYNC, [
            'part' => '1/' . (count($lineParts) + 1),
            'contactId' => $route->contactId,
            'contactSearch' => $d['contactSearch'],
            'billFrom' => $route->billFrom,
            'elasticSyncOverlap' => self::limit($d['elasticOverlap']),
            'doubleBilling' => self::limit($d['doubleBilling']),
            'priceComparison' => self::limit(array_map(function (array $row) {
                $equal = true;
                foreach ($row['lines'] as $line) {
                    $equal = $equal && $line['equal'];
                }
                unset($row['lines']);
                return $row + ['allLinesEqual' => $equal];
            }, $d['elasticComparison'])),
        ]);
        foreach ($lineParts as $index => $part) {
            $this->notifier->report($id, Notifier::ELASTIC_SYNC, ['part' => ($index + 2) . '/' . (count($lineParts) + 1), 'lines' => $part]);
        }
        if ($archive !== []) {
            $this->notifier->report($id, Notifier::ARCHIVE_STORED, $archive);
        }
        $this->notifier->report($id, Notifier::WRITE_GATE, $gate + ['configuredMode' => $configured, 'version' => self::PLUGIN_VERSION]);

        $totals = $d['totals'];
        $this->notifier->report($id, Notifier::DIAGNOSE_SUMMARY, [
            'route' => $route->code,
            'period' => $period,
            'trigger' => $trigger,
            'mode' => $mode,
            'verdict' => $d['verdict'],
            'stops' => array_keys($d['stops']),
            'bill' => [
                'transfers' => $totals['transferCount'], 'catchUp' => $totals['catchUpCount'], 'lines' => $totals['lineCount'],
                'corrections' => $totals['correctionCount'],
                'net' => MoneyFormatter::formatGerman($totals['netCents']), 'vat' => MoneyFormatter::formatGerman($totals['vatCents']),
                'gross' => MoneyFormatter::formatGerman($totals['grossCents']), 'netExact' => TransferPricing::formatTT($totals['netTT']),
            ],
            'month' => [
                'transfers' => $d['monthTotals']['transferCount'], 'lines' => $d['monthTotals']['lineCount'],
                'net' => MoneyFormatter::formatGerman($d['monthTotals']['netCents']),
                'vat' => MoneyFormatter::formatGerman($d['monthTotals']['vatCents']),
                'gross' => MoneyFormatter::formatGerman($d['monthTotals']['grossCents']),
                'zeroPrice' => self::limit($d['monthAll']['zeroPrice']),
                'note' => 'alle Warenausgänge der Strecke mit Buchungsdatum im Monat, ohne Stichtag und Verzeichnis (Abnahme v0.1)',
            ],
            'prices' => [
                'salesPriceId' => $route->salesPriceId, 'gross' => $global->salesPriceGross, 'taxPercent' => $global->taxPercent,
                'discountPercent' => $global->discountPercent, 'capturedPrices' => $d['capturedPrices'],
                'captureIndexError' => $d['captureIndexError'],
            ],
            'corrections' => $d['corrections'],
            'archive' => $file === '' ? null : ['file' => $file, 'version' => $archive['version'], 'written' => $archive['written'], 'reason' => $archive['reason'], 'sha256' => $sha],
            'plannedOrder' => [
                'typeId' => 1,
                'plentyId' => $route->plentyId,
                'contactId' => $test ? $global->testContactId : $route->contactId,
                'warehouseId' => $route->senderWarehouseId,
                'itemId' => $route->placeholderItemId,
                'variationId' => $route->placeholderVariationId,
                'quantity' => 1,
                'priceNet' => MoneyFormatter::formatPlain($totals['netCents']),
                'vatPercent' => $global->taxPercent,
                'externalOrderId' => $d['externalOrderId'],
                'itemName' => $itemName,
                'itemNameLength' => $itemName === null ? null : mb_strlen($itemName),
                'invoiceDate' => PeriodHelper::documentDate($period),
            ],
            'mailPlan' => [
                'to' => ConfigValue::maskEmails($test ? [$global->testAddress] : $route->mailTo),
                'cc' => ConfigValue::maskEmails($test ? [] : $route->mailCc),
                'subject' => PositionText::mailSubject($route->issuer, $route->recipient, $period, $totals['grossCents'], $test),
                'templateId' => $global->mailTemplateId,
            ],
            'client' => $d['client'],
            'existingOrders' => $d['existingOrders'],
            'writeGate' => $gate['reason'],
        ]);
    }

    /**
     * Cross-check with the other system (spec 5.5, diagnosis only in v0.1): its goods out to this company in $period
     * (REST, read-only) against this system's goods in (inbound transfers), plus the stock movement probe.
     */
    private function runCounterpart(GlobalSettings $global, string $period, DateTimeImmutable $now): array
    {
        $id = 'Gegenprüfung ' . $global->ownSystem . ' ' . $period;
        $foreign = [];
        foreach (SystemDefaults::foreignRoutes($global->ownSystem) as $code) {
            $route = SystemDefaults::route($code);
            $foreign[$code] = ['senderWarehouseId' => $route['senderWarehouseId'], 'receiverWarehouseId' => $route['receiverWarehouseId']];
        }
        $start = PeriodHelper::cycleStart($period)->modify('-' . self::WINDOW_MARGIN_DAYS . ' days');
        $end = PeriodHelper::cycleEnd($period)->modify('+' . self::WINDOW_MARGIN_DAYS . ' days');
        if ($end > $now) {
            $end = $now;
        }
        $context = ['period' => $period, 'remoteBaseUrl' => $global->remoteBaseUrl, 'foreignRoutes' => array_keys($foreign)];
        $result = ['result' => self::RESULT_OK];
        try {
            $own = $this->transfers->transfers($start, $end);
            $overview = TransferClassifier::overview($own['transfers'], $this->routePairs($global), $period);
            $actual = [];
            foreach ($overview['inbound'] as $transfer) {
                $numbers = [];
                foreach ($transfer['items'] as $item) {
                    $numbers[(int)$item['variationId']] = $this->prices->variation((int)$item['variationId'])['number'];
                }
                $actual = array_merge($actual, CounterpartMatcher::itemLines($transfer, $numbers));
            }
            $context['ownInbound'] = ['transfers' => count($overview['inbound']), 'lines' => count($actual)];

            if (!$global->remoteConfigured()) {
                $context['remote'] = 'not configured (Reiter „Anderes System“)';
                $result = ['result' => self::RESULT_OK, 'remote' => false];
            } else {
                $login = $this->counterpart->connect($global->remoteBaseUrl, $global->remoteUser, $global->remotePassword);
                $context['login'] = $login;
                if ($login['ok']) {
                    $remote = $this->counterpart->transfers($start, $end);
                    $expected = CounterpartMatcher::outboundLines($remote['transfers'], $foreign, $period, $global->minStatusHundredths, $global->cancelledStatuses);
                    $match = CounterpartMatcher::match($expected, $actual);
                    $perRoute = [];
                    foreach ($expected as $line) {
                        $key = $line['route'];
                        $perRoute[$key]['transfers'][$line['transferId']] = true;
                        $perRoute[$key]['lines'] = ($perRoute[$key]['lines'] ?? 0) + 1;
                        $perRoute[$key]['quantity'] = ($perRoute[$key]['quantity'] ?? 0) + (int)$line['quantity'];
                    }
                    foreach ($perRoute as $key => $values) {
                        $perRoute[$key]['transfers'] = array_keys($values['transfers']);
                    }
                    $umb = [];
                    foreach (array_keys($foreign) as $code) {
                        $found = $this->counterpart->ordersByExternalId(PositionText::externalOrderId($code, $period));
                        $umb[$code] = [
                            'externalOrderId' => PositionText::externalOrderId($code, $period), 'error' => $found['error'],
                            'orders' => array_map(function (array $order) {
                                return ['orderId' => $order['id'], 'status' => $order['statusId'], 'invoice' => ElasticSyncCheck::invoiceState($order)];
                            }, $found['orders']),
                        ];
                    }
                    $context += [
                        'remoteSearch' => $remote['info'], 'remoteError' => $remote['error'],
                        'counterpartOutbound' => $perRoute,
                        'match' => [
                            'key' => $match['key'], 'matched' => count($match['matched']),
                            'missing' => self::limit($match['missing']), 'unexpected' => self::limit($match['unexpected']),
                            'quantityDifferences' => self::limit($match['quantityDifferences']),
                        ],
                        'counterpartInvoiceOrders' => $umb,
                        'note' => 'nur Diagnose: Wareneingang im eigenen System ist noch ungeklärt (Vorgabe 4, 5.5)',
                    ];
                    $result = ['result' => self::RESULT_OK, 'remote' => true, 'expectedLines' => count($expected), 'matched' => count($match['matched'])];
                } else {
                    $result = ['result' => self::RESULT_ERROR, 'remote' => true, 'code' => 'LOGIN_FAILED'];
                }
            }
            $this->notifier->report($id, Notifier::DIAGNOSE_COUNTERPART, $context);
        } catch (StopException $stop) {
            $this->notifier->stopFromException($id, $stop);
            $result = ['result' => self::RESULT_STOP, 'code' => $stop->stopCode()];
        } catch (\Throwable $e) {
            $this->notifier->error($id, Notifier::UNEXPECTED_ERROR, self::errorContext('counterpart', $e));
            $result = ['result' => self::RESULT_ERROR];
        }

        $warehouseId = SystemDefaults::system($global->ownSystem)['brandWarehouseId'];
        $stock = $this->stockProbe();
        $probe = $stock === null
            ? ['rows' => [], 'info' => [], 'error' => 'stock probe unavailable: ' . $this->lazyErrors['stock']]
            : $stock->movements($warehouseId, PeriodHelper::cycleStart($period), PeriodHelper::cycleEnd($period));
        $this->notifier->report($id, Notifier::DIAGNOSE_STOCK, self::summarizeStock($warehouseId, $probe, PeriodHelper::cycleStart($period), PeriodHelper::cycleEnd($period)));
        return $result;
    }

    /**
     * Stock movement probe for the log: counts, movements by reason, a few sample rows (only movement fields).
     */
    public static function summarizeStock(int $warehouseId, array $probe, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $byReason = [];
        $inWindow = 0;
        $keys = [];
        $samples = [];
        foreach ($probe['rows'] as $row) {
            foreach (array_keys($row) as $key) {
                $keys[$key] = true;
            }
            $created = PeriodHelper::parseDateTime((string)($row['createdAt'] ?? ''));
            if ($created !== null && $created >= $start && $created < $end) {
                $inWindow++;
            }
            $reason = (string)($row['reason'] ?? ($row['reasonId'] ?? ($row['reasonString'] ?? 'unknown')));
            if (!isset($byReason[$reason])) {
                $byReason[$reason] = ['count' => 0, 'quantity' => 0.0];
            }
            $byReason[$reason]['count']++;
            $byReason[$reason]['quantity'] += is_numeric($row['quantity'] ?? null) ? (float)$row['quantity'] : 0.0;
            if (count($samples) < 3) {
                $samples[] = array_intersect_key($row, array_flip(['id', 'variationId', 'itemId', 'warehouseId', 'quantity', 'reason', 'reasonId', 'reasonString', 'processRowType', 'processRowId', 'createdAt', 'purchasePrice']));
            }
        }
        ksort($byReason);
        ksort($keys);
        return [
            'warehouseId' => $warehouseId,
            'window' => ['from' => $start->format('c'), 'to' => $end->format('c')],
            'info' => $probe['info'],
            'error' => $probe['error'],
            'rowsRead' => count($probe['rows']),
            'rowsInWindow' => $inWindow,
            'byReason' => $byReason,
            'fields' => array_keys($keys),
            'samples' => $samples,
            'note' => 'Probe: Wie wird der Wareneingang im empfangenden System gebucht? (Vorgabe 4)',
        ];
    }

    private function runCapture(GlobalSettings $global, array $active, DateTimeImmutable $now): array
    {
        $id = 'Erfassung ' . $global->ownSystem . ' ' . $now->format('Y-m-d');
        $valid = array_values(array_filter($active, function (RouteSettings $route) {
            return empty($route->problems);
        }));
        if ($valid === []) {
            $this->notifier->report($id, Notifier::DAILY_CAPTURE, ['skipped' => 'no active route without configuration problems']);
            return ['result' => self::RESULT_OK, 'skipped' => true];
        }
        $mode = Mode::capToSupported($global->mode);
        try {
            $summary = $this->capture->run($global, $valid, Mode::storageRoot($mode), $now, $mode, self::PLUGIN_VERSION);
            $this->notifier->report($id, Notifier::DAILY_CAPTURE, $summary);
            return ['result' => self::RESULT_OK, 'new' => $summary['new'], 'changed' => $summary['changed'], 'file' => $summary['file']];
        } catch (StopException $stop) {
            $this->notifier->stopFromException($id, $stop);
            return ['result' => self::RESULT_STOP, 'code' => $stop->stopCode()];
        } catch (\Throwable $e) {
            $this->notifier->error($id, Notifier::UNEXPECTED_ERROR, self::errorContext('capture', $e));
            return ['result' => self::RESULT_ERROR];
        }
    }

    /**
     * Names of the warehouses and clients of the own system (spec 4: warehouse names via the plugin; spec 5.5: client).
     */
    private function systemInfo(GlobalSettings $global, array $active)
    {
        $system = SystemDefaults::system($global->ownSystem);
        $warehouseIds = [$system['brandWarehouseId'] => true, $system['partnerWarehouseId'] => true];
        $plentyIds = [$system['plentyId'] => true];
        foreach ($active as $route) {
            $warehouseIds[(int)$route->senderWarehouseId] = true;
            $warehouseIds[(int)$route->receiverWarehouseId] = true;
            $plentyIds[(int)$route->plentyId] = true;
        }
        unset($warehouseIds[0], $plentyIds[0]);
        ksort($warehouseIds);
        ksort($plentyIds);
        $warehouses = [];
        $lookup = $this->lookup();
        foreach (array_keys($warehouseIds) as $warehouseId) {
            $warehouses[] = $lookup === null ? ['id' => $warehouseId, 'error' => $this->lazyErrors['lookup']] : $lookup->warehouse($warehouseId);
        }
        $clients = [];
        foreach (array_keys($plentyIds) as $plentyId) {
            $clients[] = $this->client($plentyId);
        }
        $this->notifier->report('Run', Notifier::SYSTEM_INFO, ['ownSystem' => $global->ownSystem, 'warehouses' => $warehouses, 'clients' => $clients]);
    }

    private function client(int $plentyId): array
    {
        if (!isset($this->clients[$plentyId])) {
            $lookup = $this->lookup();
            $this->clients[$plentyId] = $lookup === null
                ? ['plentyId' => $plentyId, 'name' => '', 'error' => 'lookup unavailable: ' . $this->lazyErrors['lookup']]
                : $lookup->client($plentyId);
        }
        return $this->clients[$plentyId];
    }

    /**
     * SystemLookup (warehouse and client contracts, never used live by the Douglas plugin) is built only when needed, so
     * a contract Plenty cannot resolve costs the names and the client check (CLIENT_NOT_READY), not the whole run.
     *
     * @return SystemLookup|null
     */
    private function lookup()
    {
        if ($this->lookup === null && !isset($this->lazyErrors['lookup'])) {
            try {
                $this->lookup = pluginApp(SystemLookup::class);
            } catch (\Throwable $e) {
                $this->lazyErrors['lookup'] = TransferService::brief($e);
                $this->notifier->error('Run', Notifier::UNEXPECTED_ERROR, self::errorContext('lookup', $e));
            }
        }
        return $this->lookup;
    }

    /** @return StockProbe|null as lookup() */
    private function stockProbe()
    {
        if (isset($this->lazyErrors['stock'])) {
            return null;
        }
        try {
            return pluginApp(StockProbe::class);
        } catch (\Throwable $e) {
            $this->lazyErrors['stock'] = TransferService::brief($e);
            $this->notifier->error('Run', Notifier::UNEXPECTED_ERROR, self::errorContext('stock', $e));
            return null;
        }
    }

    /**
     * All configured routes of the own system with a code (active or not), so a transfer of an inactive route is not
     * mistaken for an unmatched one; plus the default routes of the system.
     */
    private function routePairs(GlobalSettings $global): array
    {
        $pairs = [];
        foreach (SystemDefaults::routesOf($global->ownSystem) as $code) {
            $route = SystemDefaults::route($code);
            $pairs[$code] = ['senderWarehouseId' => $route['senderWarehouseId'], 'receiverWarehouseId' => $route['receiverWarehouseId']];
        }
        foreach ($this->config->routes($global) as $route) {
            if ($route->code !== '' && $route->senderWarehouseId !== null && $route->receiverWarehouseId !== null && empty($route->problems)) {
                $pairs[$route->code] = ['senderWarehouseId' => $route->senderWarehouseId, 'receiverWarehouseId' => $route->receiverWarehouseId];
            }
        }
        return $pairs;
    }

    private function heartbeat(DateTimeImmutable $now, GlobalSettings $global, bool $newToken)
    {
        $error = null;
        try {
            $beat = $this->store->loadHeartbeat();
        } catch (\Throwable $e) {
            $beat = [];
            $error = $e->getMessage();
        }
        $ticks = is_array($beat['ticks'] ?? null) ? $beat['ticks'] : [];
        $ticks[] = $now->format('c');
        $beat['ticks'] = array_slice($ticks, -self::HEARTBEAT_TICKS);
        $today = $now->format('Y-m-d');
        $first = ($beat['lastReportedDay'] ?? null) !== $today || ($beat['lastVersion'] ?? null) !== self::PLUGIN_VERSION;
        $beat['lastReportedDay'] = $today;
        $beat['lastVersion'] = self::PLUGIN_VERSION;
        try {
            $this->store->saveHeartbeat($beat);
        } catch (\Throwable $e) {
            $error = $error !== null ? $error : $e->getMessage();
        }
        if ($first || $error !== null && $newToken) {
            $this->notifier->report('Run', Notifier::HEARTBEAT, [
                'now' => $now->format('c'), 'version' => self::PLUGIN_VERSION, 'ownSystem' => $global->ownSystem,
                'runDay' => PeriodHelper::isRunDay($now, $global->executionDay), 'runTokenPending' => $newToken,
                'storageError' => $error,
            ]);
        }
    }

    /**
     * Refreshes the run lock with the run's time plus the time spent (review 2): a long run does not look stale to the
     * next tick, and a run that lost its lock to another one stops before writing anything more.
     */
    private function keepLock(DateTimeImmutable $now, float $startedAt): bool
    {
        if (!$this->lockLost && $this->store->refreshLock($now->modify('+' . (int)(microtime(true) - $startedAt) . ' seconds'))) {
            return true;
        }
        // From now on this run saves nothing global any more (the other run's state wins).
        $this->lockLost = true;
        $this->notifier->error('Run', Notifier::STATE_ERROR, ['key' => StateStore::LOCK_KEY, 'message' => 'lock no longer held by this run', 'action' => 'run stopped']);
        return false;
    }

    private function reportOncePerDay(string $today, string $code, array $context)
    {
        try {
            $beat = $this->store->loadHeartbeat();
            if (($beat['lastStateErrorDay'] ?? null) === $today) {
                return;
            }
            $beat['lastStateErrorDay'] = $today;
            $this->store->saveHeartbeat($beat);
        } catch (\Throwable $e) {
            $context['heartbeatError'] = $e->getMessage();
        }
        $this->notifier->error('Run', $code, $context);
    }

    private function saveGlobal(array $state): bool
    {
        try {
            $this->store->saveGlobal($state);
            return true;
        } catch (\Throwable $e) {
            $this->notifier->error('Run', Notifier::STATE_ERROR, ['key' => StateStore::GLOBAL_KEY, 'message' => $e->getMessage(), 'action' => 'save']);
            return false;
        }
    }

    /** One line of the diagnoseLines log: our price next to the comparison prices (spec 5.3). */
    private static function logLine(array $line, array $runDay): array
    {
        $out = [
            'set' => $line['set'], 'kind' => $line['kind'], 'transfer' => $line['transferId'], 'day' => $line['bookingDay'],
            'dateSource' => $line['bookingDateSource'], 'status' => $line['status'], 'variation' => $line['variationId'],
            'number' => $line['number'], 'name' => $line['name'], 'qty' => $line['quantity'],
            'salesPrice' => TransferPricing::plainTT((int)$line['salesPrice']), 'net' => MoneyFormatter::formatPlain((int)$line['netCents']),
            'unit' => TransferPricing::plainTT((int)$line['unitTT']), 'amount' => TransferPricing::plainTT((int)$line['lineTT']),
            'source' => $line['priceSource'], 'capturedOn' => $line['capturedOn'],
            'orderPriceNet' => $line['orderPriceNet'], 'purchasePrice' => $line['purchasePrice'],
        ];
        $main = $runDay['price'] ?? null;
        foreach ($runDay['compare'] ?? [] as $salesPriceId => $price) {
            if ($price !== $main) {
                $out['salesPrice' . $salesPriceId] = $price;
            }
        }
        $storage = $runDay['storageCosts'] ?? null;
        if ($storage !== null && MoneyFormatter::toCents($storage) !== (int)$line['netCents']) {
            $out['storageCosts'] = $storage;
        }
        if ($line['firstInvoice'] !== '') {
            $out['firstInvoice'] = $line['firstInvoice'];
        }
        return $out;
    }

    private static function limit(array $list): array
    {
        if (count($list) <= self::LOG_LIST_LIMIT) {
            return $list;
        }
        return array_merge(array_slice($list, 0, self::LOG_LIST_LIMIT), [['more' => count($list) - self::LOG_LIST_LIMIT]]);
    }

    private static function limitLists(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_array($value) && array_keys($value) === range(0, count($value) - 1)) {
                $context[$key] = self::limit($value);
            }
        }
        return $context;
    }

    private static function errorContext(string $stage, \Throwable $e): array
    {
        return ['stage' => $stage, 'exception' => get_class($e), 'message' => $e->getMessage(), 'file' => basename($e->getFile()) . ':' . $e->getLine()];
    }

    /** @return int|null */
    private static function pluginSetIdOrNull()
    {
        try {
            return pluginSetId();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
