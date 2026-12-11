<?php

namespace FleekyTransferBilling\Helpers;

use FleekyTransferBilling\Models\StopException;

/**
 * The one decision whether a route and month may be written to Plenty (spec 5.7, 5.10; pattern of the Douglas plugin).
 *
 * v0.1 never writes: Mode::MAX_SUPPORTED is DIAGNOSE, so decide() always ends with MODE_DIAGNOSE, and src/ contains no
 * call that creates or changes an order or a document (tests/Unit/Compliance/WritePathsTest.php). The table for TEST and
 * LIVE (evaluate()) is already defined and tested, so v0.2 only raises the cap and adds exactly one call site per write,
 * each preceded by assertPermits().
 */
class WriteGate
{
    const OK = 'OK';
    const MODE_DIAGNOSE = 'MODE_DIAGNOSE';
    const VERDICT_STOP = 'VERDICT_STOP';
    const NOTHING_TO_BILL = 'NOTHING_TO_BILL';
    /** The state already holds order_created: never a second order for the month (spec 5.10). */
    const ALREADY_CREATED = 'ALREADY_CREATED';
    /** TEST needs the test contact "TEST Umbuchungsrechnung" (spec 5.7). */
    const TEST_CONTACT_MISSING = 'TEST_CONTACT_MISSING';

    const VERDICT_READY = 'READY';
    const VERDICT_NOTHING = 'NOTHING_TO_BILL';
    const VERDICT_STOP_VALUE = 'STOP';

    const TARGET_TEST_CONTACT = 'testContact';
    const TARGET_REAL_CONTACT = 'realContact';

    /**
     * Decision for the configured (effective) mode, capped to this version.
     *
     * @param int|null $testContactId
     * @return array ['open' => bool, 'reason' => string, 'mode' => capped mode, 'target' => testContact|realContact|null]
     */
    public static function decide(string $effectiveMode, string $verdict, bool $orderCreated, $testContactId): array
    {
        return self::evaluate(Mode::capToSupported($effectiveMode), $verdict, $orderCreated, $testContactId);
    }

    /**
     * The table without the version cap (tests and the next versions).
     *
     * @param int|null $testContactId
     */
    public static function evaluate(string $mode, string $verdict, bool $orderCreated, $testContactId): array
    {
        $mode = Mode::normalize($mode);
        if ($mode === Mode::DIAGNOSE) {
            return self::closed($mode, self::MODE_DIAGNOSE);
        }
        if ($orderCreated) {
            return self::closed($mode, self::ALREADY_CREATED);
        }
        if ($verdict === self::VERDICT_NOTHING) {
            return self::closed($mode, self::NOTHING_TO_BILL);
        }
        if ($verdict !== self::VERDICT_READY) {
            return self::closed($mode, self::VERDICT_STOP);
        }
        if ($mode === Mode::TEST) {
            if ($testContactId === null || $testContactId <= 0) {
                return self::closed($mode, self::TEST_CONTACT_MISSING);
            }
            return ['open' => true, 'reason' => self::OK, 'mode' => $mode, 'target' => self::TARGET_TEST_CONTACT];
        }
        return ['open' => true, 'reason' => self::OK, 'mode' => $mode, 'target' => self::TARGET_REAL_CONTACT];
    }

    /**
     * Called directly before every write call (from v0.2).
     *
     * @throws StopException WRITE_GATE if the gate is not open
     */
    public static function assertPermits(array $decision, string $route, string $period)
    {
        if (($decision['open'] ?? false) !== true) {
            throw new StopException(StopException::WRITE_GATE, 'Write gate closed for ' . $route . ' ' . $period, [
                'route' => $route, 'period' => $period, 'reason' => $decision['reason'] ?? 'unknown',
            ]);
        }
    }

    private static function closed(string $mode, string $reason): array
    {
        return ['open' => false, 'reason' => $reason, 'mode' => $mode, 'target' => null];
    }
}
