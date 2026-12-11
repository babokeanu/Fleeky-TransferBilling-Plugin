<?php

namespace FleekyTransferBilling\Services;

use FleekyTransferBilling\Models\StopException;
use Plenty\Plugin\Log\Loggable;

/**
 * Single place for log output (Daten » Log).
 *
 * report() and error() are visible without activating the log level; info/debug are not, so everything the
 * user must see is logged with report() or error(). Codes resolve to resources/lang/{de,en}/Log.properties.
 * v0.1 and v0.2 only log; the error mail to the configured error address follows with v0.3 (spec v0.1: no mail).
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
    const DIAGNOSE_SUMMARY = 'diagnoseSummary';
    const DIAGNOSE_MIRAKL = 'diagnoseMirakl';
    const DIAGNOSE_ORDER = 'diagnoseOrder';
    const UNEXPECTED_ERROR = 'unexpectedError';
    const STATE_ERROR = 'stateError';
    const TICK = 'tick';
    const HEARTBEAT = 'heartbeat';

    // v0.2 write path (docs/v02-design.md 7); dumps of orders and previews go through ConfigValue::maskEmailsDeep().
    const WRITE_GATE = 'writeGate';
    const DIAG_GUARDS = 'diagGuards';
    const DIAG_VAT = 'diagVat';
    const ORDER_PREVIEW = 'orderPreview';
    const ORDER_UPDATED = 'orderUpdated';
    const ORDER_TOTALS_CHECKED = 'orderTotalsChecked';
    const INVOICE_REQUESTED = 'invoiceRequested';
    const INVOICE_PENDING = 'invoicePending';
    const INVOICE_CREATED = 'invoiceCreated';
    const INVOICE_PDF_LOADED = 'invoicePdfLoaded';
    const STEP_SKIPPED = 'stepSkipped';
    const TEST_ORDER_RUN = 'testOrderRun';

    /** Codes logged with report()/error(); all need de and en texts. */
    const CODES = [
        self::RUN_STARTED, self::RUN_FINISHED, self::RUN_LOCKED, self::MANUAL_RUN, self::MODE_CAPPED,
        self::CONFIG_WARNING, self::DIAGNOSE_SUMMARY, self::DIAGNOSE_MIRAKL, self::DIAGNOSE_ORDER,
        self::UNEXPECTED_ERROR, self::STATE_ERROR, self::TICK, self::HEARTBEAT,
        self::WRITE_GATE, self::DIAG_GUARDS, self::DIAG_VAT, self::ORDER_PREVIEW, self::ORDER_UPDATED,
        self::ORDER_TOTALS_CHECKED, self::INVOICE_REQUESTED, self::INVOICE_PENDING, self::INVOICE_CREATED,
        self::INVOICE_PDF_LOADED, self::STEP_SKIPPED, self::TEST_ORDER_RUN,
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
     * A STOP for one country (spec 5.7). Logged as error so it is always visible.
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

    /** "Douglas AT 2026-09" — shown as identifier column in Daten » Log. */
    public static function identifier(string $country, string $period): string
    {
        return 'Douglas ' . $country . ' ' . $period;
    }
}
