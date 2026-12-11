<?php

namespace FleekyTransferBilling\Helpers;

/**
 * Corrections of transfers that were already billed (spec 5.8 point 3): only the difference is billed, plus or minus,
 * at the price of the first invoice, as a line "Korrektur" that names that invoice. Never a reversal, never a
 * correction invoice (spec 3 "Nachträge").
 *
 * Registry (state/<system>/billed.json, written from v0.2 after invoice_verified):
 *   ['transfers' => [transferId => ['route', 'period', 'invoiceNumber', 'lines' => [['variationId', 'quantity',
 *    'unitTT', 'number', 'name'], ...]]]]
 * The quantities in the registry are what has been billed so far, corrections included (the registry is updated after
 * every verified invoice).
 */
class CorrectionCalculator
{
    const SOURCE_FIRST_INVOICE = 'erste Rechnung';

    /**
     * @param array $registry billed registry (see above)
     * @param array $current transferId => normalized transfer, or null if the transfer no longer exists (deleted).
     *                       Transfers not in $current were not looked up and are skipped.
     * @param array $pair the route's ['senderWarehouseId', 'receiverWarehouseId']: a billed transfer whose warehouses
     *                    changed away from the route is credited in full (the goods did not go to the other company)
     * @return array ['lines' => correction lines (archive line format), 'newVariations' => [['transferId',
     *               'variationId', 'quantity', 'invoiceNumber']] (positions added after billing, priced by the caller),
     *               'invalid' => positions that cannot be compared (STOP), 'incomplete' => transfers without warehouses
     *               (STOP), 'deleted' => ids, 'moved' => ids,
     *               'checked' => int, 'unchanged' => int]
     */
    public static function corrections(array $registry, array $current, string $route, array $cancelled = TransferClassifier::DEFAULT_CANCELLED_STATUSES, array $pair = []): array
    {
        $lines = [];
        $newVariations = [];
        $invalid = [];
        $incomplete = [];
        $deleted = [];
        $moved = [];
        $checked = 0;
        $unchanged = 0;
        $entries = is_array($registry['transfers'] ?? null) ? $registry['transfers'] : [];
        ksort($entries);
        foreach ($entries as $transferId => $entry) {
            $transferId = (int)$transferId;
            if (($entry['route'] ?? null) !== $route || !array_key_exists($transferId, $current)) {
                continue;
            }
            $checked++;
            $transfer = $current[$transferId];
            $billed = self::billedQuantities($entry);
            if ($transfer === null) {
                $deleted[] = $transferId;
            } elseif ($transfer['senderWarehouseId'] === null || $transfer['receiverWarehouseId'] === null) {
                // Missing data is never a credit (verification 11.12.2026): the runner stops (TRANSFER_DATA_MISSING).
                $incomplete[] = ['transferId' => $transferId, 'problems' => $transfer['relationProblems'] ?? []];
                continue;
            }
            $wasMoved = $transfer !== null && $pair !== []
                && ($transfer['senderWarehouseId'] !== $pair['senderWarehouseId'] || $transfer['receiverWarehouseId'] !== $pair['receiverWarehouseId']);
            if ($wasMoved) {
                $moved[] = $transferId;
            }
            $gone = $transfer === null || $wasMoved || TransferClassifier::isCancelled($transfer, $cancelled);
            if (!$gone) {
                $problems = self::invalidPositions($transfer);
                if ($problems !== []) {
                    // Never turn an unreadable quantity into a credit: the runner stops (INVALID_QUANTITY / UNEXPECTED_ITEM_TYPE).
                    $invalid = array_merge($invalid, $problems);
                    continue;
                }
            }
            $now = $gone ? [] : self::currentQuantities($transfer);
            $changed = false;
            foreach ($billed as $variationId => $line) {
                $diff = ($now[$variationId] ?? 0) - $line['quantity'];
                if ($diff === 0) {
                    continue;
                }
                $changed = true;
                $lines[] = self::line($transferId, $transfer, $entry, $variationId, $line, $diff, $gone, $wasMoved);
            }
            foreach ($now as $variationId => $quantity) {
                if (!isset($billed[$variationId]) && $quantity !== 0) {
                    $changed = true;
                    $newVariations[] = [
                        'transferId' => $transferId, 'variationId' => $variationId, 'quantity' => $quantity,
                        'invoiceNumber' => (string)($entry['invoiceNumber'] ?? ''),
                    ];
                }
            }
            if (!$changed) {
                $unchanged++;
            }
        }
        return [
            'lines' => $lines, 'newVariations' => $newVariations, 'invalid' => $invalid, 'incomplete' => $incomplete,
            'deleted' => $deleted, 'moved' => $moved,
            'checked' => $checked, 'unchanged' => $unchanged,
        ];
    }

    /**
     * Positions of a billed transfer that cannot be compared: not an item, or not a whole quantity.
     *
     * @return array[] ['transferId', 'itemId', 'typeId', 'quantity', 'problem' => itemType|quantity]
     */
    private static function invalidPositions(array $transfer): array
    {
        $invalid = [];
        foreach ($transfer['items'] ?? [] as $item) {
            $problem = null;
            if ((int)$item['typeId'] !== TransferNormalizer::ITEM_TYPE_VARIATION) {
                $problem = 'itemType';
            } elseif (TransferPricing::wholeQuantity($item['quantity']) === null) {
                $problem = 'quantity';
            }
            if ($problem !== null) {
                $invalid[] = ['transferId' => (int)$transfer['id'], 'itemId' => $item['id'], 'typeId' => $item['typeId'], 'quantity' => $item['quantity'], 'problem' => $problem];
            }
        }
        return $invalid;
    }

    /** @return array variationId => ['quantity' => int, 'unitTT' => int, 'number' => string, 'name' => string] */
    private static function billedQuantities(array $entry): array
    {
        $billed = [];
        foreach (is_array($entry['lines'] ?? null) ? $entry['lines'] : [] as $line) {
            $variationId = (int)($line['variationId'] ?? 0);
            if (!isset($billed[$variationId])) {
                $billed[$variationId] = [
                    'quantity' => 0, 'unitTT' => (int)($line['unitTT'] ?? 0),
                    'number' => (string)($line['number'] ?? ''), 'name' => (string)($line['name'] ?? ''),
                ];
            }
            $billed[$variationId]['quantity'] += (int)($line['quantity'] ?? 0);
        }
        ksort($billed);
        return $billed;
    }

    /** @return int[] variationId => quantity of the item positions (whole numbers only) */
    private static function currentQuantities(array $transfer): array
    {
        $now = [];
        foreach ($transfer['items'] ?? [] as $item) {
            if ((int)$item['typeId'] !== TransferNormalizer::ITEM_TYPE_VARIATION) {
                continue;
            }
            $quantity = TransferPricing::wholeQuantity($item['quantity']);
            $variationId = (int)$item['variationId'];
            $now[$variationId] = ($now[$variationId] ?? 0) + ($quantity === null ? 0 : $quantity);
        }
        ksort($now);
        return $now;
    }

    /** @param array|null $transfer */
    private static function line(int $transferId, $transfer, array $entry, int $variationId, array $billed, int $diff, bool $gone, bool $moved): array
    {
        $status = 'gelöscht';
        if ($transfer !== null) {
            $status = $transfer['statusId'] . ($moved ? ' (Lager geändert)' : ($gone ? ' (storniert)' : ''));
        }
        return [
            'kind' => TransferClassifier::KIND_CORRECTION,
            'transferId' => $transferId,
            'bookingDay' => $transfer === null ? '' : TransferNormalizer::bookingDay($transfer),
            'bookingDateSource' => $transfer === null ? '' : $transfer['bookingDateSource'],
            'status' => $status,
            'from' => $transfer === null ? null : $transfer['senderWarehouseId'],
            'to' => $transfer === null ? null : $transfer['receiverWarehouseId'],
            'variationId' => $variationId,
            'number' => $billed['number'],
            'name' => $billed['name'],
            'quantity' => $diff,
            'salesPrice' => 0,
            'salesPriceIsGross' => true,
            'netCents' => 0,
            'unitTT' => $billed['unitTT'],
            'lineTT' => $diff * $billed['unitTT'],
            'priceSource' => self::SOURCE_FIRST_INVOICE,
            'capturedOn' => null,
            'orderPriceNet' => null,
            'purchasePrice' => null,
            'firstInvoice' => (string)($entry['invoiceNumber'] ?? ''),
        ];
    }
}
