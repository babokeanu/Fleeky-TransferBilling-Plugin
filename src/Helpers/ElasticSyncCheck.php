<?php

namespace FleekyTransferBilling\Helpers;

/**
 * Transition from elastic_sync (spec 5.9). Pure logic over normalized sales orders of the receiving contact.
 *
 * elastic_sync created one order per transfer: type 1, order property 66 (origin) = "elastic_sync", property 7 (external
 * order number) = the transfer id, property 33 = the current invoice number, positions type 9 with priceOriginalNet
 * = net sales price and discount 50 % (live FL 452052 → invoice 2020317287, 0.00 €).
 *
 * - overlap: elastic_sync orders for transfers booked from the cutoff on (logged in every diagnosis, elasticSyncOverlap);
 * - doubleBilling: transfers to bill that already have an order with property 7 = transfer id and a non-reversed
 *   invoice (STOP DOUBLE_BILLING; the plugin never reverses anything itself);
 * - comparison: our transfer price per line next to elastic_sync's price (acceptance of v0.1).
 */
class ElasticSyncCheck
{
    const PROPERTY_EXTERNAL_ORDER_ID = 7;
    const PROPERTY_DOCUMENT_NUMBER = 33;
    const PROPERTY_ORIGIN = 66;
    const ORIGIN_ELASTIC_SYNC = 'elastic_sync';
    const ITEM_TYPE_SHIPPING = 6;

    const INVOICE_TYPES = ['invoice', 'invoice_external', 'multi_invoice'];
    const REVERSAL_TYPES = ['reversal_document', 'multi_reversal_document'];
    const IGNORED_STATUSES = ['deleted', 'faulty'];

    public static function isElasticSync(array $order): bool
    {
        return trim((string)($order['properties'][self::PROPERTY_ORIGIN] ?? '')) === self::ORIGIN_ELASTIC_SYNC;
    }

    /** @return int|null the transfer id in property 7, if it is a number */
    public static function transferReference(array $order)
    {
        $value = trim((string)($order['properties'][self::PROPERTY_EXTERNAL_ORDER_ID] ?? ''));
        return preg_match('/^\d{1,12}$/', $value) ? (int)$value : null;
    }

    /**
     * Invoice state from the order documents (as the Douglas plugin): an order counts as invoiced if it has more
     * invoices than reversals; deleted and faulty documents do not count. Without any document in the answer, a value in
     * property 33 (document number) counts as an active invoice (fail closed).
     *
     * @return array ['invoices' => int, 'reversals' => int, 'active' => bool, 'invoiceNumber' => string,
     *               'numbers' => string[], 'documentsLoaded' => bool, 'source' => documents|property33]
     */
    public static function invoiceState(array $order): array
    {
        $invoices = 0;
        $reversals = 0;
        $numbers = [];
        foreach ($order['documents'] ?? [] as $document) {
            if (in_array($document['status'], self::IGNORED_STATUSES, true)) {
                continue;
            }
            if (in_array($document['type'], self::INVOICE_TYPES, true)) {
                $invoices++;
                $numbers[] = $document['number'];
            } elseif (in_array($document['type'], self::REVERSAL_TYPES, true)) {
                $reversals++;
            }
        }
        $property = trim((string)($order['properties'][self::PROPERTY_DOCUMENT_NUMBER] ?? ''));
        $documentsLoaded = !empty($order['documents']);
        $active = $invoices > $reversals;
        $source = 'documents';
        if (!$documentsLoaded && $property !== '') {
            // No documents in the answer (relation not loaded?) but a document number in property 33: count it as an
            // active invoice (fail closed: DOUBLE_BILLING rather than a second invoice).
            $active = true;
            $source = 'property33';
        }
        $last = $numbers === [] ? '' : $numbers[count($numbers) - 1];
        return [
            'invoices' => $invoices,
            'reversals' => $reversals,
            'active' => $active,
            'invoiceNumber' => $active ? ($property !== '' ? $property : $last) : '',
            'numbers' => $numbers,
            'documentsLoaded' => $documentsLoaded,
            'source' => $source,
        ];
    }

    /** Net amount of an order's positions in cents: quantity × priceOriginalNet × (100 − discount) %, without shipping. */
    public static function orderNetCents(array $order): int
    {
        $tt = 0;
        foreach ($order['items'] ?? [] as $item) {
            if ((int)$item['typeId'] === self::ITEM_TYPE_SHIPPING) {
                continue;
            }
            $tt += self::itemNetTT($item);
        }
        return MoneyFormatter::divRound($tt, TransferPricing::TT_PER_CENT);
    }

    /**
     * @param array[] $orders normalized sales orders of the receiving contact
     * @param array $bookingDays transferId => booking day (YYYY-MM-DD) of the known transfers
     * @return array[] elastic_sync orders whose transfer is booked from $billFrom on (unknown transfer: order created from then on)
     */
    public static function overlap(array $orders, array $bookingDays, string $billFrom): array
    {
        $overlap = [];
        foreach ($orders as $order) {
            if (!self::isElasticSync($order)) {
                continue;
            }
            $transferId = self::transferReference($order);
            $day = $transferId !== null && isset($bookingDays[$transferId]) ? $bookingDays[$transferId] : '';
            $basis = 'transfer';
            if ($day === '') {
                $created = PeriodHelper::parseDateTime((string)$order['createdAt']);
                $day = $created === null ? '' : $created->setTimezone(PeriodHelper::timezone())->format('Y-m-d');
                $basis = 'orderCreatedAt';
            }
            if ($day === '' || strcmp($day, $billFrom) < 0) {
                continue;
            }
            $state = self::invoiceState($order);
            $overlap[] = [
                'orderId' => $order['id'], 'transferId' => $transferId, 'day' => $day, 'dayBasis' => $basis,
                'status' => $order['statusId'], 'invoiceNumber' => $state['invoiceNumber'], 'invoiceActive' => $state['active'],
                'invoices' => $state['invoices'], 'reversals' => $state['reversals'], 'netCents' => self::orderNetCents($order),
            ];
        }
        return $overlap;
    }

    /**
     * @param int[] $transferIds transfers the month would bill
     * @return array[] one entry per order with property 7 = such a transfer and a non-reversed invoice
     */
    public static function doubleBilling(array $orders, array $transferIds): array
    {
        $wanted = array_flip(array_map('intval', $transferIds));
        $found = [];
        foreach ($orders as $order) {
            $transferId = self::transferReference($order);
            if ($transferId === null || !isset($wanted[$transferId])) {
                continue;
            }
            $state = self::invoiceState($order);
            if (!$state['active']) {
                continue;
            }
            $found[] = [
                'transferId' => $transferId, 'orderId' => $order['id'], 'invoiceNumber' => $state['invoiceNumber'],
                'netCents' => self::orderNetCents($order), 'origin' => (string)($order['properties'][self::PROPERTY_ORIGIN] ?? ''),
            ];
        }
        return $found;
    }

    /**
     * Our lines next to elastic_sync's positions, per transfer (matched by name and quantity).
     *
     * @param array[] $lines archive lines (ArchiveBuilder::buildLines)
     * @return array[] per transfer: transferId, orderId, ourNetCents, elasticNetCents, differenceCents, lines
     */
    public static function comparison(array $orders, array $lines): array
    {
        $byTransfer = [];
        foreach ($orders as $order) {
            $transferId = self::transferReference($order);
            if ($transferId !== null && self::isElasticSync($order)) {
                $byTransfer[$transferId] = $order;
            }
        }
        $grouped = [];
        foreach ($lines as $line) {
            $grouped[$line['transferId']][] = $line;
        }
        ksort($grouped);
        $result = [];
        foreach ($grouped as $transferId => $transferLines) {
            $order = $byTransfer[$transferId] ?? null;
            $ourTT = [];
            $rows = [];
            $used = [];
            foreach ($transferLines as $line) {
                $ourTT[] = $line['lineTT'];
                $match = $order === null ? null : self::matchItem($order['items'], $line, $used);
                $rows[] = [
                    'variationId' => $line['variationId'], 'name' => $line['name'], 'quantity' => $line['quantity'],
                    'ourUnitTT' => $line['unitTT'],
                    'elasticPriceOriginalNet' => $match === null ? null : $match['priceOriginalNet'],
                    'elasticDiscount' => $match === null ? null : $match['discount'],
                    'elasticUnitTT' => $match === null ? null : self::itemUnitTT($match),
                    'equal' => $match !== null && self::itemUnitTT($match) === $line['unitTT'],
                ];
            }
            $our = TransferPricing::totalCents($ourTT);
            $elastic = $order === null ? null : self::orderNetCents($order);
            $result[] = [
                'transferId' => $transferId,
                'orderId' => $order === null ? null : $order['id'],
                'invoiceNumber' => $order === null ? '' : self::invoiceState($order)['invoiceNumber'],
                'ourNetCents' => $our,
                'elasticNetCents' => $elastic,
                'differenceCents' => $elastic === null ? null : $our - $elastic,
                'lines' => $rows,
            ];
        }
        return $result;
    }

    /** Unit price after discount in TT, e.g. 37.81 with 50 % → 189050. */
    public static function itemUnitTT(array $item): int
    {
        $price = $item['priceOriginalNet'] ?? null;
        $tt = $price === null ? 0 : MoneyFormatter::toTenThousandths($price);
        $discount = $item['discount'] ?? 0;
        if (($item['isPercentage'] ?? true) === true) {
            return MoneyFormatter::divRound($tt * (100 - (int)round((float)$discount)), 100);
        }
        return $tt - MoneyFormatter::toTenThousandths($discount === null ? 0 : $discount);
    }

    private static function itemNetTT(array $item): int
    {
        $quantity = TransferPricing::wholeQuantity($item['quantity']);
        return $quantity === null ? 0 : $quantity * self::itemUnitTT($item);
    }

    /**
     * First unused order item with the same quantity and name (case-insensitive), else the same quantity only.
     *
     * @param bool[] $used item index => true
     * @return array|null
     */
    private static function matchItem(array $items, array $line, array &$used)
    {
        foreach ([true, false] as $withName) {
            foreach ($items as $index => $item) {
                if (isset($used[$index]) || (int)$item['typeId'] === self::ITEM_TYPE_SHIPPING
                    || TransferPricing::wholeQuantity($item['quantity']) !== (int)$line['quantity']) {
                    continue;
                }
                if ($withName && mb_strtolower(trim((string)$item['name'])) !== mb_strtolower(trim((string)$line['name']))) {
                    continue;
                }
                $used[$index] = true;
                return $item;
            }
        }
        return null;
    }
}
