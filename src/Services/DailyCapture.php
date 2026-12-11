<?php

namespace FleekyTransferBilling\Services;

use DateTimeImmutable;
use FleekyTransferBilling\Helpers\PeriodHelper;
use FleekyTransferBilling\Helpers\TransferClassifier;
use FleekyTransferBilling\Helpers\TransferNormalizer;
use FleekyTransferBilling\Helpers\TransferPricing;
use FleekyTransferBilling\Models\GlobalSettings;
use FleekyTransferBilling\Models\RouteSettings;

/**
 * Daily capture (spec 5.1): once a day all new and changed outbound transfers of the active routes with the sales price
 * of that day, stored write-once as <root>capture/<system>/<YYYY-MM>/<YYYY-MM-DD>.json. The monthly archive takes the
 * price of the first capture of each transfer position (ArchiveBuilder::resolvePrice), so the price at booking time
 * is kept even if the sales price changes later.
 *
 * The working copy <root>state/<system>/captured.json (capture index) remembers per transfer the fingerprint of its
 * last capture and the captured price per variation. A captured price above 0 is never replaced; a price of 0 or a
 * missing price is replaced by the next capture that finds one.
 */
class DailyCapture
{
    /** Transfers created in the current month and the two months before are looked at every day. */
    const LOOKBACK_MONTHS = 2;
    const INDEX_SCHEMA = 1;

    const CHANGE_NEW = 'new';
    const CHANGE_CHANGED = 'changed';
    const CHANGE_PRICE_MISSING = 'priceMissing';

    /** @var TransferService */
    private $transfers;
    /** @var SalesPriceService */
    private $prices;
    /** @var ArchiveService */
    private $archive;
    /** @var StateStore */
    private $store;

    public function __construct(TransferService $transfers, SalesPriceService $prices, ArchiveService $archive, StateStore $store)
    {
        $this->transfers = $transfers;
        $this->prices = $prices;
        $this->archive = $archive;
        $this->store = $store;
    }

    /**
     * @param RouteSettings[] $routes active routes without configuration problems
     * @return array summary for the log
     * @throws \RuntimeException|\FleekyTransferBilling\Models\StopException on search or storage errors
     */
    public function run(GlobalSettings $global, array $routes, string $root, DateTimeImmutable $now, string $mode, string $pluginVersion): array
    {
        $now = $now->setTimezone(PeriodHelper::timezone());
        $day = $now->format('Y-m-d');
        $from = PeriodHelper::cycleStart(PeriodHelper::currentPeriod($now))->modify('-' . self::LOOKBACK_MONTHS . ' months');
        $search = $this->transfers->transfers($from, $now);

        $pairs = [];
        $salesPriceIds = [];
        foreach ($routes as $route) {
            $pairs[$route->code] = ['senderWarehouseId' => $route->senderWarehouseId, 'receiverWarehouseId' => $route->receiverWarehouseId];
            $salesPriceIds[$route->code] = (int)$route->salesPriceId;
        }

        $indexKey = StateStore::captureIndexKey($root, $global->ownSystem);
        $indexReset = null;
        try {
            $index = $this->store->loadJson($indexKey);
        } catch (\Throwable $e) {
            // Not valid JSON: keep a copy and start anew (the capture files themselves stay). A storage error rethrows.
            $indexReset = $this->store->quarantine($indexKey, $now);
            if ($indexReset === null) {
                throw $e;
            }
            $index = null;
        }
        if ($index === null) {
            $index = ['schema' => self::INDEX_SCHEMA, 'system' => $global->ownSystem, 'transfers' => []];
        }
        $known = is_array($index['transfers'] ?? null) ? $index['transfers'] : [];

        $collected = [];
        $unchanged = 0;
        foreach ($search['transfers'] as $transfer) {
            $class = TransferClassifier::classify($transfer, $pairs);
            if ($class['class'] !== TransferClassifier::OUTBOUND) {
                continue;
            }
            $id = (string)$transfer['id'];
            $fingerprint = TransferNormalizer::fingerprint($transfer);
            $previous = is_array($known[$id] ?? null) ? $known[$id] : null;
            if ($previous === null) {
                $change = self::CHANGE_NEW;
            } elseif (($previous['fingerprint'] ?? null) !== $fingerprint) {
                $change = self::CHANGE_CHANGED;
            } elseif (self::hasMissingPrice($previous, $transfer)) {
                $change = self::CHANGE_PRICE_MISSING;
            } else {
                $unchanged++;
                continue;
            }
            $collected[] = ['transfer' => $transfer, 'route' => $class['route'], 'change' => $change, 'fingerprint' => $fingerprint];
        }

        $documentTransfers = [];
        $zeroPrices = 0;
        foreach ($collected as $entry) {
            $transfer = $entry['transfer'];
            $salesPriceId = $salesPriceIds[$entry['route']];
            $lines = [];
            foreach ($transfer['items'] as $item) {
                if ((int)$item['typeId'] !== TransferNormalizer::ITEM_TYPE_VARIATION) {
                    $lines[] = ['itemId' => $item['id'], 'typeId' => $item['typeId'], 'name' => $item['name']];
                    continue;
                }
                $variationId = (int)$item['variationId'];
                $price = $this->prices->salesPrice($salesPriceId, $variationId);
                $variation = $this->prices->variation($variationId);
                $netCents = null;
                $unitTT = null;
                if ($price['price'] !== null && $price['price'] > 0) {
                    $netCents = TransferPricing::netCents($price['price'], $global->salesPriceGross, $global->taxPercent);
                    $unitTT = TransferPricing::unitTT($netCents, $global->discountPercent);
                } else {
                    $zeroPrices++;
                }
                $compare = [];
                foreach ($global->compareSalesPriceIds as $compareId) {
                    if ((int)$compareId !== $salesPriceId) {
                        $compare[(int)$compareId] = $this->prices->salesPrice((int)$compareId, $variationId)['price'];
                    }
                }
                $lines[] = [
                    'typeId' => TransferNormalizer::ITEM_TYPE_VARIATION, 'variationId' => $variationId,
                    'number' => $variation['number'], 'name' => $variation['name'] !== '' ? $variation['name'] : $item['name'],
                    'quantity' => $item['quantity'], 'salesPriceId' => $salesPriceId, 'salesPrice' => $price['price'],
                    'salesPriceError' => $price['error'], 'salesPriceIsGross' => $global->salesPriceGross,
                    'netCents' => $netCents, 'unitTT' => $unitTT, 'compare' => $compare,
                    'storageCosts' => $variation['storageCosts'], 'orderPriceNet' => $item['priceNet'],
                    'purchasePrice' => $item['purchasePrice'],
                ];
            }
            $documentTransfers[] = [
                'id' => (int)$transfer['id'], 'route' => $entry['route'], 'change' => $entry['change'],
                'fingerprint' => $entry['fingerprint'], 'statusId' => $transfer['statusId'],
                'createdAt' => $transfer['createdAt'], 'updatedAt' => $transfer['updatedAt'],
                'bookingDate' => $transfer['bookingDate'], 'bookingDateSource' => $transfer['bookingDateSource'],
                'dates' => $transfer['dates'], 'senderWarehouseId' => $transfer['senderWarehouseId'],
                'receiverWarehouseId' => $transfer['receiverWarehouseId'], 'lines' => $lines,
            ];
        }

        $stored = null;
        if ($documentTransfers !== []) {
            $stored = $this->archive->storeCapture($root, $global->ownSystem, $day, [
                'system' => $global->ownSystem, 'day' => $day, 'capturedAt' => $now->format('c'), 'mode' => $mode,
                'pluginVersion' => $pluginVersion, 'taxPercent' => $global->taxPercent,
                'discountPercent' => $global->discountPercent, 'transfers' => $documentTransfers,
            ]);
            foreach ($documentTransfers as $captured) {
                $known[(string)$captured['id']] = self::indexEntry($known[(string)$captured['id']] ?? null, $captured, $day, $stored['key']);
            }
            ksort($known, SORT_NUMERIC);
            $index['transfers'] = $known;
            $index['updatedAt'] = $now->format('c');
            $this->store->saveJson($indexKey, $index);
        }

        $changes = array_count_values(array_column($collected, 'change'));
        return [
            'day' => $day,
            'system' => $global->ownSystem,
            'root' => $root,
            'search' => $search['info'],
            'routes' => array_keys($pairs),
            'new' => $changes[self::CHANGE_NEW] ?? 0,
            'changed' => $changes[self::CHANGE_CHANGED] ?? 0,
            'priceMissingBefore' => $changes[self::CHANGE_PRICE_MISSING] ?? 0,
            'unchanged' => $unchanged,
            'positionsWithoutPrice' => $zeroPrices,
            'file' => $stored === null ? null : $stored['key'],
            'sha256' => $stored === null ? null : $stored['sha256'],
            'transferIds' => array_column($documentTransfers, 'id'),
            'indexSize' => count($known),
            'indexReset' => $indexReset,
        ];
    }

    /**
     * Captured prices of the index as "transferId/variationId" => ['salesPrice' => number, 'capturedOn' => day]
     * (input of ArchiveBuilder::buildLines()).
     */
    public static function capturedPrices(array $index): array
    {
        $prices = [];
        foreach (is_array($index['transfers'] ?? null) ? $index['transfers'] : [] as $transferId => $entry) {
            foreach (is_array($entry['prices'] ?? null) ? $entry['prices'] : [] as $variationId => $price) {
                if (is_array($price)) {
                    $prices[(int)$transferId . '/' . (int)$variationId] = [
                        'salesPrice' => $price['salesPrice'] ?? null,
                        'capturedOn' => $price['capturedOn'] ?? null,
                    ];
                }
            }
        }
        return $prices;
    }

    /**
     * @param mixed $previous
     */
    public static function indexEntry($previous, array $captured, string $day, string $file): array
    {
        $previous = is_array($previous) ? $previous : [];
        $prices = is_array($previous['prices'] ?? null) ? $previous['prices'] : [];
        foreach ($captured['lines'] as $line) {
            if (!isset($line['variationId'])) {
                continue;
            }
            $key = (string)$line['variationId'];
            $old = $prices[$key]['salesPrice'] ?? null;
            $hasOld = (is_int($old) || is_float($old)) && $old > 0;
            $hasNew = (is_int($line['salesPrice']) || is_float($line['salesPrice'])) && $line['salesPrice'] > 0;
            if (!$hasOld && ($hasNew || !isset($prices[$key]))) {
                $prices[$key] = ['salesPrice' => $line['salesPrice'], 'capturedOn' => $day, 'salesPriceId' => $line['salesPriceId']];
            }
        }
        ksort($prices, SORT_NUMERIC);
        return [
            'route' => $captured['route'],
            'fingerprint' => $captured['fingerprint'],
            'firstSeen' => $previous['firstSeen'] ?? $day,
            'lastCaptured' => $day,
            'file' => $file,
            'prices' => $prices,
        ];
    }

    /** True if a position of the transfer has no captured price above 0 yet. */
    private static function hasMissingPrice(array $previous, array $transfer): bool
    {
        foreach ($transfer['items'] as $item) {
            if ((int)$item['typeId'] !== TransferNormalizer::ITEM_TYPE_VARIATION) {
                continue;
            }
            $price = $previous['prices'][(string)$item['variationId']]['salesPrice'] ?? null;
            if (!(is_int($price) || is_float($price)) || $price <= 0) {
                return true;
            }
        }
        return false;
    }
}
