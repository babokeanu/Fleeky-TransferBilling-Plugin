<?php

namespace FleekyTransferBilling\Helpers;

/**
 * Cross-check between the two systems (spec 5.5). Pure logic.
 *
 * - goods out of the other system (its outbound transfers to this company, read via REST) against goods in of this
 *   system (inbound transfers, later the stock movements): diagnosis only until it is clear how incoming goods are
 *   booked (spec 4 "Wareneingang", 5.5). Matched by item number where both sides have one, else by item name, with
 *   equal quantities.
 * - the counterpart's archive against its invoice and its transfers (from v0.3: STOP COUNTERPART_MISMATCH).
 */
class CounterpartMatcher
{
    const KEY_NUMBER = 'number';
    const KEY_NAME = 'name';

    /**
     * Item positions of the transfers that $routes bill, booked in $period with a billable status.
     *
     * @param array[] $transfers normalized transfers of one system
     * @param array $routes code => ['senderWarehouseId', 'receiverWarehouseId']
     * @return array[] transferId, route, bookingDay, status, variationId, number, name, quantity, priceNet
     */
    public static function outboundLines(array $transfers, array $routes, string $period, int $minHundredths, array $cancelled = TransferClassifier::DEFAULT_CANCELLED_STATUSES): array
    {
        $lines = [];
        foreach ($transfers as $transfer) {
            $class = TransferClassifier::classify($transfer, $routes);
            if ($class['class'] !== TransferClassifier::OUTBOUND || TransferNormalizer::bookingPeriod($transfer) !== $period
                || !TransferClassifier::isBillableStatus($transfer, $minHundredths, $cancelled)) {
                continue;
            }
            foreach (self::itemLines($transfer) as $line) {
                $lines[] = ['route' => $class['route']] + $line;
            }
        }
        return $lines;
    }

    /** @return array[] item positions of one transfer in the line format of outboundLines() (without route) */
    public static function itemLines(array $transfer, array $numbers = []): array
    {
        $lines = [];
        foreach ($transfer['items'] ?? [] as $item) {
            if ((int)$item['typeId'] !== TransferNormalizer::ITEM_TYPE_VARIATION) {
                continue;
            }
            $variationId = (int)$item['variationId'];
            $lines[] = [
                'transferId' => (int)$transfer['id'],
                'bookingDay' => TransferNormalizer::bookingDay($transfer),
                'status' => $transfer['statusId'],
                'variationId' => $variationId,
                'number' => (string)($numbers[$variationId] ?? ''),
                'name' => (string)$item['name'],
                'quantity' => TransferPricing::wholeQuantity($item['quantity']),
                'priceNet' => $item['priceNet'],
            ];
        }
        return $lines;
    }

    /**
     * @param array[] $expected lines that should arrive (the other system's goods out)
     * @param array[] $actual lines that arrived here (goods in)
     * @return array ['key' => number|name, 'matched' => [...], 'missing' => [...], 'unexpected' => [...],
     *               'quantityDifferences' => [...]]
     */
    public static function match(array $expected, array $actual): array
    {
        $key = self::KEY_NUMBER;
        foreach (array_merge($expected, $actual) as $line) {
            if (trim((string)$line['number']) === '') {
                $key = self::KEY_NAME;
                break;
            }
        }
        $want = self::sumByKey($expected, $key);
        $have = self::sumByKey($actual, $key);
        $matched = [];
        $missing = [];
        $differences = [];
        foreach ($want as $k => $entry) {
            if (!isset($have[$k])) {
                $missing[] = $entry;
            } elseif ($have[$k]['quantity'] !== $entry['quantity']) {
                $differences[] = ['key' => $k, 'expected' => $entry['quantity'], 'actual' => $have[$k]['quantity'],
                    'expectedTransfers' => $entry['transferIds'], 'actualTransfers' => $have[$k]['transferIds']];
            } else {
                $matched[] = $entry;
            }
        }
        $unexpected = [];
        foreach ($have as $k => $entry) {
            if (!isset($want[$k])) {
                $unexpected[] = $entry;
            }
        }
        return ['key' => $key, 'matched' => $matched, 'missing' => $missing, 'unexpected' => $unexpected, 'quantityDifferences' => $differences];
    }

    /**
     * Checks a counterpart archive (the .json of ArchiveBuilder::build) against itself, its invoice amount and the
     * counterpart's own transfers (spec 5.5 "Gegenprüfung"). Every problem is one entry; an empty list means it fits.
     *
     * @param array $archive decoded archive JSON
     * @param int|null $invoiceNetCents net amount of the counterpart invoice (null: not checked)
     * @param array[] $outbound outboundLines() of the counterpart for the archive's route and period
     * @return string[] problems
     */
    public static function checkArchive(array $archive, $invoiceNetCents, array $outbound): array
    {
        $problems = [];
        $lines = is_array($archive['lines'] ?? null) ? $archive['lines'] : [];
        $totals = is_array($archive['totals'] ?? null) ? $archive['totals'] : [];
        $sum = TransferPricing::totalCents(array_map(function (array $line) {
            return (int)($line['lineTT'] ?? 0);
        }, $lines));
        if ((int)($totals['netCents'] ?? -1) !== $sum) {
            $problems[] = 'archive total ' . ($totals['netCents'] ?? 'missing') . ' != sum of lines ' . $sum;
        }
        if ($invoiceNetCents !== null && (int)$invoiceNetCents !== $sum) {
            $problems[] = 'invoice net ' . $invoiceNetCents . ' != archive ' . $sum;
        }
        $route = (string)($archive['meta']['route'] ?? '');
        $period = (string)($archive['meta']['period'] ?? '');
        if (PositionText::archiveBaseName($route, $period, (int)($archive['meta']['version'] ?? 0)) . '.csv' !== ($archive['meta']['csvFile'] ?? null)) {
            $problems[] = 'archive file name does not match route, period and version';
        }
        $billed = [];
        foreach ($lines as $line) {
            if (($line['kind'] ?? '') === TransferClassifier::KIND_TRANSFER) {
                $key = (int)$line['transferId'] . '/' . (int)$line['variationId'];
                $billed[$key] = ($billed[$key] ?? 0) + (int)$line['quantity'];
            }
        }
        $actual = [];
        foreach ($outbound as $line) {
            if (($line['route'] ?? $route) !== $route) {
                continue;
            }
            $key = (int)$line['transferId'] . '/' . (int)$line['variationId'];
            $actual[$key] = ($actual[$key] ?? 0) + (int)$line['quantity'];
        }
        ksort($billed);
        ksort($actual);
        foreach ($billed as $key => $quantity) {
            if (!isset($actual[$key])) {
                $problems[] = 'archive line ' . $key . ' has no transfer position';
            } elseif ($actual[$key] !== $quantity) {
                $problems[] = 'archive line ' . $key . ' quantity ' . $quantity . ' != transfer ' . $actual[$key];
            }
        }
        foreach ($actual as $key => $quantity) {
            if (!isset($billed[$key])) {
                $problems[] = 'transfer position ' . $key . ' is not in the archive';
            }
        }
        return $problems;
    }

    /** @return array key => ['key', 'quantity', 'transferIds', 'names', 'numbers'] */
    private static function sumByKey(array $lines, string $key): array
    {
        $sums = [];
        foreach ($lines as $line) {
            $k = $key === self::KEY_NUMBER ? mb_strtolower(trim((string)$line['number'])) : self::normalizeName((string)$line['name']);
            if (!isset($sums[$k])) {
                $sums[$k] = ['key' => $k, 'quantity' => 0, 'transferIds' => [], 'names' => [], 'numbers' => []];
            }
            $sums[$k]['quantity'] += (int)$line['quantity'];
            foreach (['transferIds' => (int)$line['transferId'], 'names' => (string)$line['name'], 'numbers' => (string)$line['number']] as $field => $value) {
                if (!in_array($value, $sums[$k][$field], true)) {
                    $sums[$k][$field][] = $value;
                }
            }
        }
        ksort($sums);
        return $sums;
    }

    /** "  Wax  Kit Heater " → "wax kit heater" */
    public static function normalizeName(string $name): string
    {
        return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $name)));
    }
}
