<?php

namespace FleekyTransferBilling\Helpers;

/**
 * Builds the priced lines of a route and month and the archive files (spec 5.3, 5.4). Pure logic.
 *
 * The archive is the basis of every cross-check: Umbuchungen_<route>_<YYYY-MM>_v<n>.csv (";", UTF-8 with BOM, German
 * numbers) and the same data as .json with all raw values. rawHash is the SHA-256 of the lines alone (no time, mode or
 * version), so an unchanged month never produces a new version; csvSha256 is the checksum of the CSV file itself.
 */
class ArchiveBuilder
{
    const SOURCE_CAPTURE = 'erfassung';
    const SOURCE_RUN_DAY = 'lauftag';

    const COLUMNS = [
        'Art', 'Umbuchungsauftrag', 'Buchungsdatum', 'Status', 'Lager von', 'Lager nach', 'Varianten-ID', 'Artikelnummer',
        'Artikelname', 'Menge', 'Verkaufspreis', 'Netto-Einzelpreis', 'Verrechnungspreis', 'Zeilenbetrag netto',
        'Preisquelle', 'Erste Rechnung',
    ];

    /**
     * Prices every item position of the selected transfers.
     *
     * @param array[] $selected [['transfer' => normalized transfer, 'kind' => TransferClassifier::KIND_*], ...]
     * @param array $variations variationId => ['number' => string, 'name' => string]
     * @param array $captured "transferId/variationId" => ['salesPrice' => number|null, 'capturedOn' => 'YYYY-MM-DD']
     * @param array $runDay variationId => ['price' => number|null, 'error' => string|null]
     * @return array ['lines' => [...], 'zeroPrice' => [...], 'unexpectedItems' => [...], 'invalidQuantities' => [...]]
     */
    public static function buildLines(array $selected, array $variations, array $captured, array $runDay, bool $isGross, int $taxPercent, int $discountPercent): array
    {
        $lines = [];
        $zeroPrice = [];
        $unexpected = [];
        $invalid = [];
        foreach ($selected as $entry) {
            $transfer = $entry['transfer'];
            $transferId = (int)$transfer['id'];
            foreach ($transfer['items'] as $item) {
                if ((int)$item['typeId'] !== TransferNormalizer::ITEM_TYPE_VARIATION) {
                    $unexpected[] = ['transferId' => $transferId, 'itemId' => $item['id'], 'typeId' => $item['typeId'], 'name' => $item['name']];
                    continue;
                }
                $variationId = (int)$item['variationId'];
                $quantity = TransferPricing::wholeQuantity($item['quantity']);
                $info = $variations[$variationId] ?? [];
                $number = (string)($info['number'] ?? '');
                // The position name of the transfer ("Lash & Brow Elixir"); the variation name is often only an attribute
                // ("Single", "Y-Tool": real AM data 14.12.2026) and is the fallback.
                $name = trim((string)$item['name']) !== '' ? (string)$item['name'] : (string)($info['name'] ?? '');
                if ($quantity === null) {
                    $invalid[] = ['transferId' => $transferId, 'variationId' => $variationId, 'quantity' => $item['quantity']];
                    continue;
                }
                $price = self::resolvePrice($transferId, $variationId, $captured, $runDay);
                if ($price === null) {
                    $zeroPrice[] = [
                        'variationId' => $variationId, 'number' => $number, 'name' => $name, 'transferId' => $transferId,
                        'reason' => (string)($runDay[$variationId]['error'] ?? 'price 0 or missing'),
                    ];
                    continue;
                }
                $netCents = TransferPricing::netCents($price['salesPrice'], $isGross, $taxPercent);
                if ($netCents <= 0) {
                    // e.g. 0.005 € gross: above 0, but 0.00 € net – no invented price, no 0 € line (spec 5.3)
                    $zeroPrice[] = [
                        'variationId' => $variationId, 'number' => $number, 'name' => $name, 'transferId' => $transferId,
                        'reason' => 'net price rounds to 0.00 (' . $price['source'] . ')',
                    ];
                    continue;
                }
                $unitTT = TransferPricing::unitTT($netCents, $discountPercent);
                $lines[] = [
                    'kind' => $entry['kind'],
                    'transferId' => $transferId,
                    'bookingDay' => TransferNormalizer::bookingDay($transfer),
                    'bookingDateSource' => $transfer['bookingDateSource'],
                    'status' => $transfer['statusId'],
                    'from' => $transfer['senderWarehouseId'],
                    'to' => $transfer['receiverWarehouseId'],
                    'variationId' => $variationId,
                    'number' => $number,
                    'name' => $name,
                    'quantity' => $quantity,
                    'salesPrice' => MoneyFormatter::toTenThousandths($price['salesPrice']),
                    'salesPriceIsGross' => $isGross,
                    'netCents' => $netCents,
                    'unitTT' => $unitTT,
                    'lineTT' => TransferPricing::lineTT($quantity, $unitTT),
                    'priceSource' => $price['source'],
                    'capturedOn' => $price['capturedOn'],
                    'orderPriceNet' => $item['priceNet'],
                    'purchasePrice' => $item['purchasePrice'],
                    'firstInvoice' => '',
                ];
            }
        }
        return ['lines' => $lines, 'zeroPrice' => self::uniqueZeroPrice($zeroPrice), 'unexpectedItems' => $unexpected, 'invalidQuantities' => $invalid];
    }

    /**
     * Positions added to an already billed transfer after its invoice (CorrectionCalculator newVariations) are billed as
     * "Korrektur" at the price of capture or run day, with the first invoice named (spec 5.8 point 3).
     *
     * @param array[] $newVariations [['transferId', 'variationId', 'quantity', 'invoiceNumber'], ...]
     * @param array $transfers transferId => normalized transfer
     * @return array as buildLines()
     */
    public static function priceNewPositions(array $newVariations, array $transfers, array $variations, array $captured, array $runDay, bool $isGross, int $taxPercent, int $discountPercent): array
    {
        $entries = [];
        $invoices = [];
        foreach ($newVariations as $new) {
            $transfer = $transfers[$new['transferId']] ?? null;
            if ($transfer === null) {
                continue;
            }
            $item = null;
            foreach ($transfer['items'] as $candidate) {
                if ((int)$candidate['typeId'] === TransferNormalizer::ITEM_TYPE_VARIATION && (int)$candidate['variationId'] === (int)$new['variationId']) {
                    $item = $candidate;
                    break;
                }
            }
            if ($item === null) {
                continue;
            }
            $item['quantity'] = (int)$new['quantity'];
            $transfer['items'] = [$item];
            $entries[] = ['transfer' => $transfer, 'kind' => TransferClassifier::KIND_CORRECTION];
            $invoices[(int)$new['transferId']] = (string)$new['invoiceNumber'];
        }
        $built = self::buildLines($entries, $variations, $captured, $runDay, $isGross, $taxPercent, $discountPercent);
        foreach ($built['lines'] as $index => $line) {
            $built['lines'][$index]['firstInvoice'] = $invoices[$line['transferId']] ?? '';
        }
        return $built;
    }

    /**
     * Captured price if it is above 0 (spec 5.3: the price of the capture day); otherwise the run day's price
     * (preisquelle=lauftag); null if neither is above 0 (ZERO_PRICE, the plugin never invents a price).
     *
     * @return array|null ['salesPrice' => number, 'source' => erfassung|lauftag, 'capturedOn' => day|null]
     */
    public static function resolvePrice(int $transferId, int $variationId, array $captured, array $runDay)
    {
        $capture = $captured[$transferId . '/' . $variationId] ?? null;
        if (is_array($capture) && self::positive($capture['salesPrice'] ?? null)) {
            return ['salesPrice' => $capture['salesPrice'], 'source' => self::SOURCE_CAPTURE, 'capturedOn' => $capture['capturedOn'] ?? null];
        }
        $price = $runDay[$variationId]['price'] ?? null;
        if (self::positive($price)) {
            return ['salesPrice' => $price, 'source' => self::SOURCE_RUN_DAY, 'capturedOn' => null];
        }
        return null;
    }

    /**
     * @return array lineCount, transferCount (transfers billed as "Umbuchung" or "Nachtrag Vormonat"), catchUpCount
     *               (transfers), correctionCount (lines), correctionTransferCount, netTT, netCents, vatCents, grossCents
     */
    public static function totals(array $lines, int $taxPercent): array
    {
        $transfers = [];
        $catchUp = [];
        $corrected = [];
        $corrections = 0;
        $lineTTs = [];
        foreach ($lines as $line) {
            if ($line['kind'] === TransferClassifier::KIND_CORRECTION) {
                $corrections++;
                $corrected[$line['transferId']] = true;
            } else {
                $transfers[$line['transferId']] = true;
            }
            if ($line['kind'] === TransferClassifier::KIND_CATCH_UP) {
                $catchUp[$line['transferId']] = true;
            }
            $lineTTs[] = $line['lineTT'];
        }
        $net = TransferPricing::totalCents($lineTTs);
        $vat = TransferPricing::vatCents($net, $taxPercent);
        return [
            'lineCount' => count($lines),
            'transferCount' => count($transfers),
            'catchUpCount' => count($catchUp),
            'correctionCount' => $corrections,
            'correctionTransferCount' => count($corrected),
            'netTT' => array_sum($lineTTs),
            'netCents' => $net,
            'vatCents' => $vat,
            'grossCents' => $net + $vat,
        ];
    }

    /** SHA-256 of the lines of a route and month, independent of time, mode and version. */
    public static function rawHash(string $route, string $period, array $lines): string
    {
        return Checksum::ofData(['route' => $route, 'period' => $period, 'lines' => $lines]);
    }

    /**
     * @param array $meta system, company, counterCompany, route, period, mode, pluginVersion, createdAt
     * @return array ['fileBase', 'csvFile', 'jsonFile', 'csv', 'json', 'csvSha256', 'rawHash', 'totals']
     */
    public static function build(array $meta, array $lines, int $version, int $taxPercent): array
    {
        $route = (string)$meta['route'];
        $period = (string)$meta['period'];
        $totals = self::totals($lines, $taxPercent);
        $rawHash = self::rawHash($route, $period, $lines);
        $fileBase = PositionText::archiveBaseName($route, $period, $version);

        $rows = [
            CsvWriter::row([CsvWriter::text('Umbuchungsrechnung'), CsvWriter::text($route)]),
            CsvWriter::row([CsvWriter::text('System'), CsvWriter::text($meta['system'])]),
            CsvWriter::row([CsvWriter::text('Firma'), CsvWriter::text($meta['company'])]),
            CsvWriter::row([CsvWriter::text('Gegenfirma'), CsvWriter::text($meta['counterCompany'])]),
            CsvWriter::row([CsvWriter::text('Leistungsmonat'), CsvWriter::number(PeriodHelper::formatMonthYear($period))]),
            CsvWriter::row([CsvWriter::text('Anzahl Umbuchungen'), CsvWriter::number($totals['transferCount'])]),
            CsvWriter::row([CsvWriter::text('davon Nachträge'), CsvWriter::number($totals['catchUpCount'])]),
            CsvWriter::row([CsvWriter::text('Summe netto'), CsvWriter::number(MoneyFormatter::formatGerman($totals['netCents']))]),
            CsvWriter::row([CsvWriter::text('USt ' . $taxPercent . ' %'), CsvWriter::number(MoneyFormatter::formatGerman($totals['vatCents']))]),
            CsvWriter::row([CsvWriter::text('Summe brutto'), CsvWriter::number(MoneyFormatter::formatGerman($totals['grossCents']))]),
            CsvWriter::row([CsvWriter::text('Prüfsumme Rohdaten (SHA-256)'), CsvWriter::text($rawHash)]),
            CsvWriter::row([CsvWriter::text('Erstellt'), CsvWriter::number($meta['createdAt'])]),
            CsvWriter::row([CsvWriter::text('Plugin-Version'), CsvWriter::number($meta['pluginVersion'])]),
            CsvWriter::row([CsvWriter::text('Modus'), CsvWriter::text($meta['mode'])]),
            '',
            CsvWriter::row(array_map([CsvWriter::class, 'text'], self::COLUMNS)),
        ];
        foreach ($lines as $line) {
            $rows[] = CsvWriter::row([
                CsvWriter::text($line['kind']),
                CsvWriter::number($line['transferId']),
                CsvWriter::number(self::germanDate($line['bookingDay'])),
                CsvWriter::number($line['status']),
                CsvWriter::number($line['from']),
                CsvWriter::number($line['to']),
                CsvWriter::number($line['variationId']),
                CsvWriter::text($line['number']),
                CsvWriter::text($line['name']),
                CsvWriter::number($line['quantity']),
                CsvWriter::number(TransferPricing::formatTT((int)$line['salesPrice'])),
                CsvWriter::number(MoneyFormatter::formatGerman((int)$line['netCents'])),
                CsvWriter::number(TransferPricing::formatTT((int)$line['unitTT'])),
                CsvWriter::number(TransferPricing::formatTT((int)$line['lineTT'])),
                CsvWriter::text($line['priceSource']),
                CsvWriter::text($line['firstInvoice']),
            ]);
        }
        $csv = CsvWriter::document($rows);
        $csvSha256 = Checksum::sha256($csv);

        $jsonData = [
            'meta' => $meta + ['version' => $version, 'csvFile' => $fileBase . '.csv'],
            'totals' => $totals,
            'rawHash' => $rawHash,
            'csvSha256' => $csvSha256,
            'lines' => $lines,
        ];
        $json = json_encode($jsonData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($json)) {
            throw new \RuntimeException('Archive JSON cannot be encoded: ' . $fileBase);
        }
        return [
            'fileBase' => $fileBase,
            'csvFile' => $fileBase . '.csv',
            'jsonFile' => $fileBase . '.json',
            'csv' => $csv,
            'json' => $json,
            'csvSha256' => $csvSha256,
            'rawHash' => $rawHash,
            'totals' => $totals,
        ];
    }

    /** "2026-12-08" → "08.12.2026" */
    public static function germanDate(string $day): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m)) {
            return $day;
        }
        return $m[3] . '.' . $m[2] . '.' . $m[1];
    }

    /** @param mixed $value */
    private static function positive($value): bool
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return false;
        }
        return MoneyFormatter::toTenThousandths($value) > 0;
    }

    /**
     * One entry per variation, with all transfers it appears in (spec 5.3: the list of all affected variations).
     */
    private static function uniqueZeroPrice(array $entries): array
    {
        $byVariation = [];
        foreach ($entries as $entry) {
            $key = $entry['variationId'];
            if (!isset($byVariation[$key])) {
                $byVariation[$key] = $entry;
                $byVariation[$key]['transferIds'] = [];
                unset($byVariation[$key]['transferId']);
            }
            if (!in_array($entry['transferId'], $byVariation[$key]['transferIds'], true)) {
                $byVariation[$key]['transferIds'][] = $entry['transferId'];
            }
        }
        ksort($byVariation);
        return array_values($byVariation);
    }
}
