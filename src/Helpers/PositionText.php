<?php

namespace FleekyTransferBilling\Helpers;

/**
 * Texts and keys of the collective invoice (spec 5.5, 5.6).
 */
class PositionText
{
    const EXTERNAL_PREFIX = 'UMB-';
    const INBOUND_PREFIX = 'UMB-EIN-';

    /**
     * "Warenumbuchungen Fleeky an Augenmanufaktur Leistungsmonat Dezember 2026 (3 Umbuchungen, Archiv
     * Umbuchungen_FL-AM_2026-12_v1.csv, SHA-256 0123456789ab)"
     */
    public static function itemName(string $label, string $period, int $transferCount, string $archiveFile, string $sha256): string
    {
        return 'Warenumbuchungen ' . $label . ' Leistungsmonat ' . PeriodHelper::monthNameDe($period) . ' '
            . PeriodHelper::year($period) . ' (' . $transferCount . ' Umbuchungen, Archiv ' . $archiveFile . ', SHA-256 '
            . Checksum::short($sha256) . ')';
    }

    /** External order number (order property 7) of the outbound order: "UMB-FL-AM-2026-12". */
    public static function externalOrderId(string $route, string $period): string
    {
        return self::EXTERNAL_PREFIX . $route . '-' . $period;
    }

    /** External number of the inbound document in the receiving system: "UMB-EIN-FL-AM-2026-12". */
    public static function inboundExternalId(string $route, string $period): string
    {
        return self::INBOUND_PREFIX . $route . '-' . $period;
    }

    /** "Umbuchungen_FL-AM_2026-12_v1" (spec 5.4, one archive per route, spec 5.5). */
    public static function archiveBaseName(string $route, string $period, int $version): string
    {
        return 'Umbuchungen_' . $route . '_' . $period . '_v' . $version;
    }

    /**
     * Mail subject (spec 5.6): "Fleeky GmbH – Rechnung – Warenumbuchungen an Augenmanufaktur by Adam & Eve Beautylounge
     * GmbH – Leistungsmonat 12.2026 – Betrag 1.157,43 €" (gross amount of the invoice). TEST adds "[TEST] ".
     */
    public static function mailSubject(string $issuer, string $recipient, string $period, int $grossCents, bool $test): string
    {
        return ($test ? '[TEST] ' : '') . $issuer . ' – Rechnung – Warenumbuchungen an ' . $recipient . ' – Leistungsmonat '
            . PeriodHelper::formatMonthYear($period) . ' – Betrag ' . MoneyFormatter::formatGerman($grossCents) . ' €';
    }
}
