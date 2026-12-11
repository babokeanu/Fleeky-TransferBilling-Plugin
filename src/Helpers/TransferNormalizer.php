<?php

namespace FleekyTransferBilling\Helpers;

/**
 * Turns a transfer order (Plenty order type 15) in its REST/JSON form into the flat array all other helpers use.
 *
 * The same form comes from the REST API of the other system (CounterpartClient) and from the Plenty models of the own
 * system after json_encode (TransferService::plain, as OrderService::normalize in the Douglas plugin). Example FL 451825
 * (spec 4): typeId 15, status 19.6, relations warehouse 107 sender / 105 receiver, items typeId 1 with itemVariationId,
 * quantity, amounts[].priceNet and purchasePrice, dates typeId 2, 4 and 11.
 *
 * Booking date (spec 5.1): order date typeId 11, else createdAt. UNVERIFIED: the stubs name typeId 11
 * ORDER_POSSIBLE_DELIVERY (Modules/Order/Date/Models/OrderDateType.php:31), not a booking date; live FL transfers carry it
 * a few minutes before createdAt. v0.1 logs both and flags transfers whose two dates fall into different months.
 */
class TransferNormalizer
{
    const ORDER_TYPE_TRANSFER = 15;
    const ITEM_TYPE_VARIATION = 1;
    const DATE_TYPE_BOOKING = 11;
    const SOURCE_DATE_11 = 'date11';
    const SOURCE_CREATED_AT = 'createdAt';

    /**
     * @param array $order REST/JSON form of an order
     */
    public static function normalize(array $order): array
    {
        $dates = [];
        foreach (self::listOf($order['dates'] ?? null) as $date) {
            $typeId = (int)($date['typeId'] ?? 0);
            if ($typeId > 0 && is_string($date['date'] ?? null)) {
                $dates[$typeId] = $date['date'];
            }
        }
        $createdAt = is_string($order['createdAt'] ?? null) ? $order['createdAt'] : null;
        $booking = $dates[self::DATE_TYPE_BOOKING] ?? null;
        $bookingSource = self::SOURCE_DATE_11;
        if ($booking === null || PeriodHelper::parseDateTime($booking) === null) {
            $booking = $createdAt;
            $bookingSource = self::SOURCE_CREATED_AT;
        }

        $warehouses = ['sender' => [], 'receiver' => []];
        $contacts = ['sender' => [], 'receiver' => []];
        foreach (self::listOf($order['relations'] ?? null) as $relation) {
            $type = (string)($relation['referenceType'] ?? '');
            $side = (string)($relation['relation'] ?? '');
            $id = (int)($relation['referenceId'] ?? 0);
            if ($id <= 0 || !isset($warehouses[$side])) {
                continue;
            }
            if ($type === 'warehouse') {
                $warehouses[$side][] = $id;
            } elseif ($type === 'contact') {
                $contacts[$side][] = $id;
            }
        }
        $problems = [];
        $sender = self::single($warehouses['sender'], 'sender', $problems);
        $receiver = self::single($warehouses['receiver'], 'receiver', $problems);
        // Fallback to the model fields (Modules/Order/Models/Order.php warehouseSenderId/warehouseReceiverId).
        if ($sender === null && (int)($order['warehouseSenderId'] ?? 0) > 0) {
            $sender = (int)$order['warehouseSenderId'];
            $problems[] = 'sender from warehouseSenderId';
        }
        if ($receiver === null && (int)($order['warehouseReceiverId'] ?? 0) > 0) {
            $receiver = (int)$order['warehouseReceiverId'];
            $problems[] = 'receiver from warehouseReceiverId';
        }

        $properties = [];
        foreach (self::listOf($order['properties'] ?? null) as $property) {
            $typeId = (int)($property['typeId'] ?? 0);
            if ($typeId > 0) {
                $value = $property['value'] ?? null;
                $properties[$typeId] = is_string($value) || is_int($value) || is_float($value) ? (string)$value : null;
            }
        }

        $items = [];
        foreach (self::listOf($order['orderItems'] ?? null) as $item) {
            $amount = self::systemAmount(self::listOf($item['amounts'] ?? null));
            $items[] = [
                'id' => (int)($item['id'] ?? 0),
                'typeId' => (int)($item['typeId'] ?? 0),
                'variationId' => (int)($item['itemVariationId'] ?? 0),
                'quantity' => is_numeric($item['quantity'] ?? null) ? (float)$item['quantity'] : null,
                'name' => is_string($item['orderItemName'] ?? null) ? $item['orderItemName'] : '',
                'priceNet' => is_numeric($amount['priceNet'] ?? null) ? (float)$amount['priceNet'] : null,
                'priceOriginalNet' => is_numeric($amount['priceOriginalNet'] ?? null) ? (float)$amount['priceOriginalNet'] : null,
                'discount' => is_numeric($amount['discount'] ?? null) ? (float)$amount['discount'] : null,
                'isPercentage' => (bool)($amount['isPercentage'] ?? true),
                'purchasePrice' => is_numeric($amount['purchasePrice'] ?? null) ? (float)$amount['purchasePrice'] : null,
                'warehouseId' => (int)($item['warehouseId'] ?? 0),
            ];
        }

        $documents = [];
        foreach (self::listOf($order['documents'] ?? null) as $document) {
            $documents[] = [
                'id' => (int)($document['id'] ?? 0),
                'type' => (string)($document['type'] ?? ''),
                'number' => (string)($document['numberWithPrefix'] ?? ($document['number'] ?? '')),
                'status' => (string)($document['status'] ?? ''),
                'createdAt' => is_string($document['createdAt'] ?? null) ? $document['createdAt'] : null,
            ];
        }

        return [
            'id' => (int)($order['id'] ?? 0),
            'typeId' => (int)($order['typeId'] ?? 0),
            'statusId' => self::statusText($order['statusId'] ?? null),
            'statusHundredths' => self::statusHundredths($order['statusId'] ?? null),
            'plentyId' => (int)($order['plentyId'] ?? 0),
            'createdAt' => $createdAt,
            'updatedAt' => is_string($order['updatedAt'] ?? null) ? $order['updatedAt'] : null,
            'dates' => $dates,
            'bookingDate' => $booking,
            'bookingDateSource' => $bookingSource,
            'senderWarehouseId' => $sender,
            'receiverWarehouseId' => $receiver,
            'contactSenderId' => $contacts['sender'][0] ?? null,
            'contactReceiverId' => $contacts['receiver'][0] ?? null,
            'relationProblems' => $problems,
            'properties' => $properties,
            'items' => $items,
            'documents' => $documents,
        ];
    }

    /**
     * Status as hundredths: 19.6 → 1960, "19.60" → 1960, 5 → 500; null if not a status number.
     *
     * @param mixed $value
     * @return int|null
     */
    public static function statusHundredths($value)
    {
        $text = self::statusText($value);
        if ($text === null) {
            return null;
        }
        $parts = explode('.', $text);
        $fraction = isset($parts[1]) ? str_pad(substr($parts[1], 0, 2), 2, '0') : '00';
        return (int)$parts[0] * 100 + (int)$fraction;
    }

    /**
     * Canonical status text "19.6", "5", "7.99"; null if not a status number.
     *
     * @param mixed $value
     * @return string|null
     */
    public static function statusText($value)
    {
        if (is_float($value) || is_int($value)) {
            $value = number_format((float)$value, 2, '.', '');
        }
        if (!is_string($value) || !preg_match('/^\d{1,3}(\.\d{1,2})?$/', trim($value))) {
            return null;
        }
        return ConfigValue::canonicalDecimal(trim($value));
    }

    /** Booking month "YYYY-MM" in Europe/Berlin, or "" if the booking date cannot be read. */
    public static function bookingPeriod(array $transfer): string
    {
        $date = PeriodHelper::parseDateTime((string)($transfer['bookingDate'] ?? ''));
        return $date === null ? '' : $date->setTimezone(PeriodHelper::timezone())->format('Y-m');
    }

    /** Booking day "YYYY-MM-DD" in Europe/Berlin, or "". */
    public static function bookingDay(array $transfer): string
    {
        $date = PeriodHelper::parseDateTime((string)($transfer['bookingDate'] ?? ''));
        return $date === null ? '' : $date->setTimezone(PeriodHelper::timezone())->format('Y-m-d');
    }

    /**
     * True if date typeId 11 and createdAt fall into different months (Berlin): the booking month is then uncertain
     * (spec 5.1, UNVERIFIED which date is right).
     */
    public static function bookingMonthConflict(array $transfer): bool
    {
        $date11 = PeriodHelper::parseDateTime((string)($transfer['dates'][self::DATE_TYPE_BOOKING] ?? ''));
        $created = PeriodHelper::parseDateTime((string)($transfer['createdAt'] ?? ''));
        if ($date11 === null || $created === null) {
            return false;
        }
        $zone = PeriodHelper::timezone();
        return $date11->setTimezone($zone)->format('Y-m') !== $created->setTimezone($zone)->format('Y-m');
    }

    /**
     * Fingerprint of everything that affects billing: status, warehouses, booking date and the positions (variation,
     * quantity, type). A transfer whose fingerprint changed is captured again (spec 5.1 daily capture).
     */
    public static function fingerprint(array $transfer): string
    {
        $items = [];
        foreach ($transfer['items'] ?? [] as $item) {
            $items[] = [(int)$item['typeId'], (int)$item['variationId'], $item['quantity']];
        }
        usort($items, function (array $a, array $b) {
            return [$a[1], $a[0], (string)$a[2]] <=> [$b[1], $b[0], (string)$b[2]];
        });
        return Checksum::ofData([
            'status' => $transfer['statusId'] ?? null,
            'sender' => $transfer['senderWarehouseId'] ?? null,
            'receiver' => $transfer['receiverWarehouseId'] ?? null,
            'booking' => $transfer['bookingDate'] ?? null,
            'items' => $items,
        ]);
    }

    /**
     * The system-currency amount of an item (isSystemCurrency true), else the first one.
     *
     * @param array[] $amounts
     */
    private static function systemAmount(array $amounts): array
    {
        foreach ($amounts as $amount) {
            if (is_array($amount) && ($amount['isSystemCurrency'] ?? false) === true) {
                return $amount;
            }
        }
        return isset($amounts[0]) && is_array($amounts[0]) ? $amounts[0] : [];
    }

    /**
     * @param int[] $ids
     * @return int|null the only id; null and a problem for none or several different ones
     */
    private static function single(array $ids, string $side, array &$problems)
    {
        $unique = array_values(array_unique($ids));
        if (count($unique) === 1) {
            return $unique[0];
        }
        $problems[] = count($unique) === 0 ? $side . ' warehouse missing' : $side . ' warehouse ambiguous: ' . implode(',', $unique);
        return null;
    }

    /**
     * @param mixed $value
     * @return array[] the list entries that are arrays
     */
    private static function listOf($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_filter($value, function ($entry) {
            return is_array($entry);
        }));
    }
}
