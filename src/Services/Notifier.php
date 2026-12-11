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

    /** Visible without log activation. */
    public function report(string $identifier, string $code, array $context = [])
    {
        $this->getLogger($identifier)->report(self::CODE_PREFIX . $code, $context);
    }

    /** Visible without log activation. */
    public function error(string $identifier, string $code, array $context = [])
    {
        $this->getLogger($identifier)->error(self::CODE_PREFIX . $code, $context);
    }

    /** Only visible if debug logging is activated for the plugin. */
    public function debug(string $identifier, string $code, array $context = [])
    {
        $this->getLogger($identifier)->debug(self::CODE_PREFIX . $code, $context);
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
