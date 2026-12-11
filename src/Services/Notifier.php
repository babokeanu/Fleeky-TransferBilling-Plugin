<?php

namespace FleekyTransferBilling\Services;

use FleekyTransferBilling\Models\StopException;
use Plenty\Plugin\Log\Loggable;

/**
 * Single place for log output (Daten » Log), taken over from the Douglas plugin.
 *
 * report() and error() are visible without activating the log level; info/debug are not, so everything the
 * user must see is logged with report() or error(). Codes resolve to resources/lang/{de,en}/Log.properties.
 * v0.1 only logs (no mail).
 */
class Notifier
{
    use Loggable;

    const CODE_PREFIX = 'FleekyTransferBilling::Log.';

    const RUN_STARTED = 'runStarted';
    const RUN_FINISHED = 'runFinished';
    const RUN_LOCKED = 'runLocked';
    const MANUAL_RUN = 'manualRun';
    const MODE_CAPPED = 'modeCapped';
    const CONFIG_WARNING = 'configWarning';
    const UNEXPECTED_ERROR = 'unexpectedError';
    const STATE_ERROR = 'stateError';
    const TICK = 'tick';
    const HEARTBEAT = 'heartbeat';
    const SYSTEM_INFO = 'systemInfo';
    const DAILY_CAPTURE = 'dailyCapture';
    const DIAGNOSE_SUMMARY = 'diagnoseSummary';
    const DIAGNOSE_LINES = 'diagnoseLines';
    const DIAGNOSE_TRANSFERS = 'diagnoseTransfers';
    const ELASTIC_SYNC = 'elasticSync';
    const ARCHIVE_STORED = 'archiveStored';
    const WRITE_GATE = 'writeGate';
    const DIAGNOSE_COUNTERPART = 'diagnoseCounterpart';
    const DIAGNOSE_STOCK = 'diagnoseStock';

    /** Codes logged with report()/error(); all need de and en texts. */
    const CODES = [
        self::RUN_STARTED, self::RUN_FINISHED, self::RUN_LOCKED, self::MANUAL_RUN, self::MODE_CAPPED,
        self::CONFIG_WARNING, self::UNEXPECTED_ERROR, self::STATE_ERROR, self::TICK, self::HEARTBEAT, self::SYSTEM_INFO,
        self::DAILY_CAPTURE, self::DIAGNOSE_SUMMARY, self::DIAGNOSE_LINES, self::DIAGNOSE_TRANSFERS, self::ELASTIC_SYNC,
        self::ARCHIVE_STORED, self::WRITE_GATE, self::DIAGNOSE_COUNTERPART, self::DIAGNOSE_STOCK,
    ];

    /** Entries up to about 38 KB arrived in full (Douglas T1-07); larger contexts are shortened by fit(). */
    const MAX_CONTEXT_BYTES = 30000;
    const FIT_LIST_LIMITS = [40, 20, 10, 5, 2];

    /** Visible without log activation. */
    public function report(string $identifier, string $code, array $context = [])
    {
        $this->getLogger($identifier)->report(self::CODE_PREFIX . $code, self::fit($context));
    }

    /** Visible without log activation. */
    public function error(string $identifier, string $code, array $context = [])
    {
        $this->getLogger($identifier)->error(self::CODE_PREFIX . $code, self::fit($context));
    }

    /** Only visible if debug logging is activated for the plugin. */
    public function debug(string $identifier, string $code, array $context = [])
    {
        $this->getLogger($identifier)->debug(self::CODE_PREFIX . $code, self::fit($context));
    }

    /**
     * Keeps a log context below MAX_CONTEXT_BYTES (review 2): lists at any depth are cut to 40, 20, 10, 5, 2 entries
     * until it fits (marked with _truncated = original size); if nothing helps, only the top-level keys remain.
     */
    public static function fit(array $context): array
    {
        $size = strlen((string)json_encode($context, JSON_PARTIAL_OUTPUT_ON_ERROR));
        if ($size <= self::MAX_CONTEXT_BYTES) {
            return $context;
        }
        foreach (self::FIT_LIST_LIMITS as $limit) {
            $cut = self::cutLists($context, $limit);
            $cut['_truncated'] = ['bytes' => $size, 'listLimit' => $limit];
            if (strlen((string)json_encode($cut, JSON_PARTIAL_OUTPUT_ON_ERROR)) <= self::MAX_CONTEXT_BYTES) {
                return $cut;
            }
        }
        return ['_truncated' => ['bytes' => $size, 'listLimit' => 0], 'keys' => array_keys($context)];
    }

    private static function cutLists(array $data, int $limit): array
    {
        $isList = $data === [] || array_keys($data) === range(0, count($data) - 1);
        if ($isList && count($data) > $limit) {
            $data = array_slice($data, 0, $limit);
            $data[] = ['more' => 'cut to ' . $limit];
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::cutLists($value, $limit);
            }
        }
        return $data;
    }

    /**
     * A STOP for one route and month (spec 2.6). Logged as error so it is always visible.
     */
    public function stop(string $identifier, string $stopCode, array $context = [])
    {
        $this->error($identifier, self::stopLogCode($stopCode), ['stopCode' => $stopCode] + $context);
    }

    public function stopFromException(string $identifier, StopException $stop)
    {
        $this->stop($identifier, $stop->stopCode(), $stop->context());
    }

    public static function stopLogCode(string $stopCode): string
    {
        return 'stop_' . $stopCode;
    }

    /** "Umbuchung FL-AM 2026-12" — shown as identifier column in Daten » Log. */
    public static function identifier(string $route, string $period): string
    {
        return 'Umbuchung ' . $route . ' ' . $period;
    }
}
