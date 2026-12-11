<?php

namespace FleekyTransferBilling\Helpers;

/**
 * Assigns transfers to routes by the warehouse rule (spec 4 "Lagerregel", 5.2) and selects what one route bills for a
 * performance month (spec 5.8, 5.9). Pure logic.
 *
 * - outbound: sender and receiver are exactly the pair of a route (billed in this system), e.g. 107 → 105 = FL-AM;
 * - inbound: the reverse pair of a route (goods of the partner brand coming in, cross-check only), e.g. 105 → 107;
 * - unmatched: no pair fits, but a warehouse of a route is involved (e.g. a new combination 109 → 107), logged with sum;
 * - internal: no route warehouse involved (ignored, count only).
 *
 * $routes is code => ['senderWarehouseId' => int, 'receiverWarehouseId' => int] of the routes to consider.
 */
class TransferClassifier
{
    const OUTBOUND = 'outbound';
    const INBOUND = 'inbound';
    const UNMATCHED = 'unmatched';
    const INTERNAL = 'internal';
    const CLASSES = [self::OUTBOUND, self::INBOUND, self::UNMATCHED, self::INTERNAL];

    const KIND_TRANSFER = 'Umbuchung';
    const KIND_CATCH_UP = 'Nachtrag Vormonat';
    const KIND_CORRECTION = 'Korrektur';

    /** Plenty status 8 "Storniert" (8.0–8.99); UNVERIFIED for transfer orders. */
    const CANCELLED_FROM = 800;
    const CANCELLED_TO = 900;
    /**
     * Statuses that mean "cancelled" although they are >= 19.6 (live FL 11.12.2026: 19.9 "Lieferung storniert",
     * transfer 436879, never billed by elastic_sync). Configurable (general.cancelledStatuses), decision open for Keanu.
     */
    const DEFAULT_CANCELLED_STATUSES = [1990];

    /**
     * @return array ['class' => outbound|inbound|unmatched|internal, 'route' => route code or null]
     */
    public static function classify(array $transfer, array $routes): array
    {
        $sender = $transfer['senderWarehouseId'] ?? null;
        $receiver = $transfer['receiverWarehouseId'] ?? null;
        $involved = [];
        foreach ($routes as $code => $route) {
            $from = (int)$route['senderWarehouseId'];
            $to = (int)$route['receiverWarehouseId'];
            if ($sender === $from && $receiver === $to) {
                return ['class' => self::OUTBOUND, 'route' => (string)$code];
            }
            $involved[$from] = true;
            $involved[$to] = true;
        }
        foreach ($routes as $code => $route) {
            if ($sender === (int)$route['receiverWarehouseId'] && $receiver === (int)$route['senderWarehouseId']) {
                return ['class' => self::INBOUND, 'route' => (string)$code];
            }
        }
        if (($sender !== null && isset($involved[$sender])) || ($receiver !== null && isset($involved[$receiver]))
            || $sender === null || $receiver === null) {
            return ['class' => self::UNMATCHED, 'route' => null];
        }
        return ['class' => self::INTERNAL, 'route' => null];
    }

    /**
     * @param int[] $cancelled statuses in hundredths that count as cancelled (DEFAULT_CANCELLED_STATUSES)
     */
    public static function isBillableStatus(array $transfer, int $minHundredths, array $cancelled = self::DEFAULT_CANCELLED_STATUSES): bool
    {
        $status = $transfer['statusHundredths'] ?? null;
        return is_int($status) && $status >= $minHundredths && !self::isCancelled($transfer, $cancelled);
    }

    /**
     * @param int[] $cancelled statuses in hundredths that count as cancelled in addition to 8.x
     */
    public static function isCancelled(array $transfer, array $cancelled = self::DEFAULT_CANCELLED_STATUSES): bool
    {
        $status = $transfer['statusHundredths'] ?? null;
        return is_int($status) && (($status >= self::CANCELLED_FROM && $status < self::CANCELLED_TO) || in_array($status, $cancelled, true));
    }

    /**
     * What route $route bills for $period, and what the diagnosis shows next to it.
     *
     * - bill: outbound of the route, status >= minimum, booked from $billFrom (spec 5.9) and before the end of the
     *   period, not in the billed registry. Booked in the period = "Umbuchung", booked before = "Nachtrag Vormonat".
     * - monthAll: outbound of the route with a billable status booked in the period, regardless of $billFrom and the
     *   registry (acceptance of v0.1: November 2026 is before the cutoff, spec 8).
     * - beforeCutoff, alreadyBilled: ids of monthAll transfers that are not billed for these reasons.
     * - statusPending: outbound of the route booked in the period or between $billFrom and the period, status below the
     *   minimum (counted and warned, billed once the status is reached, spec 5.2).
     * - cancelled: ids of such transfers in status 8.x or a status of $cancelled (19.9 "Lieferung storniert").
     * - bookingConflicts: ids whose date 11 and createdAt lie in different months; noBookingDate: ids without a date.
     *
     * @param array[] $transfers normalized transfers
     * @param int[] $billedIds transfer ids in the billed registry
     * @param int[] $cancelled cancelled statuses in hundredths (see isCancelled)
     */
    public static function select(array $transfers, array $routes, string $route, string $period, int $minHundredths, string $billFrom, array $billedIds, array $cancelled = self::DEFAULT_CANCELLED_STATUSES): array
    {
        $billed = array_flip(array_map('intval', $billedIds));
        $start = PeriodHelper::cycleStart($period)->format('Y-m-d');
        $result = [
            'bill' => [], 'monthAll' => [], 'beforeCutoff' => [], 'alreadyBilled' => [], 'statusPending' => [],
            'cancelled' => [], 'bookingConflicts' => [], 'noBookingDate' => [],
        ];
        foreach ($transfers as $transfer) {
            $class = self::classify($transfer, $routes);
            if ($class['class'] !== self::OUTBOUND || $class['route'] !== $route) {
                continue;
            }
            $id = (int)$transfer['id'];
            $day = TransferNormalizer::bookingDay($transfer);
            if ($day === '') {
                $result['noBookingDate'][] = $id;
                continue;
            }
            $bookingPeriod = substr($day, 0, 7);
            $inPeriod = $bookingPeriod === $period;
            $catchUp = strcmp($day, $start) < 0 && strcmp($day, $billFrom) >= 0;
            if (!$inPeriod && !$catchUp) {
                continue;
            }
            if (TransferNormalizer::bookingMonthConflict($transfer)) {
                $result['bookingConflicts'][] = $id;
            }
            if (!self::isBillableStatus($transfer, $minHundredths, $cancelled)) {
                if (self::isCancelled($transfer, $cancelled)) {
                    $result['cancelled'][] = $id;
                } else {
                    $result['statusPending'][] = ['id' => $id, 'status' => $transfer['statusId'], 'bookingDay' => $day];
                }
                continue;
            }
            if ($inPeriod) {
                $result['monthAll'][] = $transfer;
            }
            if (isset($billed[$id])) {
                if ($inPeriod) {
                    $result['alreadyBilled'][] = $id;
                }
                continue;
            }
            if (strcmp($day, $billFrom) < 0) {
                $result['beforeCutoff'][] = $id;
                continue;
            }
            $result['bill'][] = ['transfer' => $transfer, 'kind' => $inPeriod ? self::KIND_TRANSFER : self::KIND_CATCH_UP];
        }
        return $result;
    }

    /**
     * System-wide overview of the transfers booked in $period (spec 5.2: inbound for the cross-check, internal as count
     * only, unmatched with sum).
     *
     * @return array ['counts' => class => n, 'byRoute' => "outbound/FL-AM" => n, 'inbound' => normalized transfers,
     *               'unmatched' => [id, sender, receiver, status, bookingDay, netCents of the order prices]]
     */
    public static function overview(array $transfers, array $routes, string $period): array
    {
        $counts = array_fill_keys(self::CLASSES, 0);
        $byRoute = [];
        $inbound = [];
        $unmatched = [];
        foreach ($transfers as $transfer) {
            if (TransferNormalizer::bookingPeriod($transfer) !== $period) {
                continue;
            }
            $class = self::classify($transfer, $routes);
            $counts[$class['class']]++;
            if ($class['route'] !== null) {
                $key = $class['class'] . '/' . $class['route'];
                $byRoute[$key] = ($byRoute[$key] ?? 0) + 1;
            }
            if ($class['class'] === self::INBOUND) {
                $inbound[] = $transfer + ['route' => $class['route']];
            } elseif ($class['class'] === self::UNMATCHED) {
                $unmatched[] = [
                    'id' => (int)$transfer['id'],
                    'sender' => $transfer['senderWarehouseId'],
                    'receiver' => $transfer['receiverWarehouseId'],
                    'status' => $transfer['statusId'],
                    'bookingDay' => TransferNormalizer::bookingDay($transfer),
                    'netCents' => self::orderNetCents($transfer),
                    'problems' => $transfer['relationProblems'] ?? [],
                ];
            }
        }
        ksort($byRoute);
        return ['counts' => $counts, 'byRoute' => $byRoute, 'inbound' => $inbound, 'unmatched' => $unmatched];
    }

    /**
     * Sum of quantity × priceNet of the transfer's item positions in cents (the order's own prices, for logs only).
     */
    public static function orderNetCents(array $transfer): int
    {
        $tenThousandths = 0;
        foreach ($transfer['items'] ?? [] as $item) {
            if ((int)$item['typeId'] !== TransferNormalizer::ITEM_TYPE_VARIATION || $item['quantity'] === null || $item['priceNet'] === null) {
                continue;
            }
            $tenThousandths += (int)round((float)$item['quantity'] * MoneyFormatter::toTenThousandths($item['priceNet']));
        }
        return MoneyFormatter::divRound($tenThousandths, 100);
    }
}
