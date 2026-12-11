<?php

namespace FleekyTransferBilling\Models;

/**
 * A STOP for one route and period (spec 2.6, 5): nothing is created or sent, the reason is logged.
 *
 * Every code has a log text "stop_<CODE>" in resources/lang/{de,en}/Log.properties. In v0.1 (DIAGNOSE) a STOP is only
 * logged: the diagnosis shows what a write mode would refuse.
 */
class StopException extends \RuntimeException
{
    /** "Eigenes System" is empty, or another required value is missing. */
    const CONFIG_INCOMPLETE = 'CONFIG_INCOMPLETE';
    /** A value is invalid, a route does not belong to this system, or two active routes share a warehouse pair. */
    const CONFIG_INVALID = 'CONFIG_INVALID';
    /** The transfer order search did not finish within its page limit (a filter key without effect, spec 7.3). */
    const ORDER_SEARCH_LIMIT = 'ORDER_SEARCH_LIMIT';
    const ORDER_SEARCH_FAILED = 'ORDER_SEARCH_FAILED';
    /** A transfer to bill has a position that is not an item (typeId != 1, spec 5.2). */
    const UNEXPECTED_ITEM_TYPE = 'UNEXPECTED_ITEM_TYPE';
    /** A position quantity is not a whole number >= 0 (not in the spec; prices are per piece). */
    const INVALID_QUANTITY = 'INVALID_QUANTITY';
    /** Sales price missing or 0 for at least one variation; all of them are listed at once (spec 5.3). */
    const ZERO_PRICE = 'ZERO_PRICE';
    /** Only corrections, the month total is negative (spec 5.3). */
    const NEGATIVE_TOTAL = 'NEGATIVE_TOTAL';
    /** A transfer to bill already has a non-reversed invoice from another order, e.g. elastic_sync (spec 5.9). */
    const DOUBLE_BILLING = 'DOUBLE_BILLING';
    /** The issuing client (plentyId) of the route cannot be read or is not set up for invoices (spec 5.5). */
    const CLIENT_NOT_READY = 'CLIENT_NOT_READY';
    /** An order UMB-<route>-<YYYY-MM> exists in Plenty but not in the plugin state (spec 5.10). */
    const ORDER_EXISTS_EXTERNAL = 'ORDER_EXISTS_EXTERNAL';
    /** The counterpart invoice does not match its archive or the counterpart transfers (spec 5.5, from v0.3). */
    const COUNTERPART_MISMATCH = 'COUNTERPART_MISMATCH';
    /** The status file cannot be read; it is never overwritten with a fresh one. */
    const STATE_UNREADABLE = 'STATE_UNREADABLE';
    const STATE_UNWRITABLE = 'STATE_UNWRITABLE';
    /** The archive file could not be written or read back with the same checksum. */
    const ARCHIVE_UNWRITABLE = 'ARCHIVE_UNWRITABLE';
    /** hash('sha256') is not available at runtime (spec 5.4). */
    const CHECKSUM_UNAVAILABLE = 'CHECKSUM_UNAVAILABLE';
    /** A billed transfer lacks data needed to compare it (e.g. its warehouses); never credited on missing data. */
    const TRANSFER_DATA_MISSING = 'TRANSFER_DATA_MISSING';
    /** A write was attempted without an open write gate (WriteGate::assertPermits; no write call exists in v0.1). */
    const WRITE_GATE = 'WRITE_GATE';

    const ALL = [
        self::CONFIG_INCOMPLETE, self::CONFIG_INVALID, self::ORDER_SEARCH_LIMIT, self::ORDER_SEARCH_FAILED,
        self::UNEXPECTED_ITEM_TYPE, self::INVALID_QUANTITY, self::ZERO_PRICE, self::NEGATIVE_TOTAL, self::DOUBLE_BILLING,
        self::CLIENT_NOT_READY, self::ORDER_EXISTS_EXTERNAL, self::COUNTERPART_MISMATCH, self::STATE_UNREADABLE,
        self::STATE_UNWRITABLE, self::ARCHIVE_UNWRITABLE, self::CHECKSUM_UNAVAILABLE, self::WRITE_GATE, self::TRANSFER_DATA_MISSING,
    ];

    /** @var string */
    private $stopCode;

    /** @var array */
    private $context;

    public function __construct(string $stopCode, string $message = '', array $context = [])
    {
        parent::__construct($message !== '' ? $message : $stopCode);
        $this->stopCode = $stopCode;
        $this->context = $context;
    }

    public function stopCode(): string
    {
        return $this->stopCode;
    }

    public function context(): array
    {
        return $this->context;
    }
}
