<?php

namespace FleekyTransferBilling\Helpers;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Performance month ("Leistungsmonat") arithmetic.
 *
 * A period is always the string "YYYY-MM". Performance month M is 1.M 00:00 – 1.(M+1) 00:00 Europe/Berlin (spec 5.1).
 * Taken over from the Douglas plugin without its Mirakl parts (spec 7.0).
 */
class PeriodHelper
{
    const TIMEZONE = 'Europe/Berlin';

    /** Latest execution day whose two control days still exist in every month (26 + 2 = 28, February). */
    const MAX_EXECUTION_DAY = 26;

    /**
     * Scheduled monthly runs happen on the execution day and on this many following days (control runs), by default
     * the 1st, 2nd and 3rd (spec 5.1). The daily capture is independent of the run days.
     */
    const CONTROL_DAYS = 2;

    /**
     * On the execution day itself runs start at this hour (Europe/Berlin), as in the Douglas plugin (spec 5.1): late
     * transfers of the last evening are booked, and the daily capture of the night has run.
     */
    const RUN_START_HOUR = 6;


    const MONTHS_EN = [
        1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June',
        7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
    ];

    const MONTHS_DE = [
        1 => 'Januar', 2 => 'Februar', 3 => 'März', 4 => 'April', 5 => 'Mai', 6 => 'Juni',
        7 => 'Juli', 8 => 'August', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Dezember',
    ];

    /**
     * Plenty's Build 2 code check forbids `new` outside `throw` (docs/stub-checks.md 5 (ao)); date_create() is
     * allowed, and a date string with a zone identifier yields that zone.
     */
    public static function timezone(): DateTimeZone
    {
        return date_create('2000-01-01 00:00:00 ' . self::TIMEZONE)->getTimezone();
    }

    public static function utc(): DateTimeZone
    {
        return date_create('2000-01-01 00:00:00 UTC')->getTimezone();
    }

    /**
     * Current time in Europe/Berlin. Built in UTC first: on PHP 8.0, date_create('now', Europe/Berlin) in the first
     * pass of the repeated hour of the DST end (25.10. 02:00-02:59) comes out one hour ahead (+01:00).
     */
    public static function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromMutable(date_create('now', self::utc()))->setTimezone(self::timezone());
    }

    /** A Unix timestamp as time in Europe/Berlin. */
    public static function fromTimestamp(int $timestamp): DateTimeImmutable
    {
        return DateTimeImmutable::createFromMutable(date_create('@' . $timestamp))->setTimezone(self::timezone());
    }

    /**
     * @return int[]|null [year, month] or null if the string is not a valid "YYYY-MM"
     */
    public static function parse(string $period)
    {
        if (!preg_match('/^(\d{4})-(\d{2})$/', trim($period), $m)) {
            return null;
        }
        $year = (int)$m[1];
        $month = (int)$m[2];
        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            return null;
        }
        return [$year, $month];
    }

    public static function isValid(string $period): bool
    {
        return self::parse($period) !== null;
    }

    /**
     * The month before the month of $today, e.g. 2026-10-03 → "2026-09".
     */
    public static function previousPeriod(DateTimeImmutable $today): string
    {
        $local = $today->setTimezone(self::timezone());
        $firstOfMonth = $local->setDate((int)$local->format('Y'), (int)$local->format('n'), 1);
        return $firstOfMonth->modify('-1 month')->format('Y-m');
    }

    public static function currentPeriod(DateTimeImmutable $today): string
    {
        return $today->setTimezone(self::timezone())->format('Y-m');
    }

    public static function normalizeExecutionDay($day): int
    {
        $day = (int)$day;
        if ($day < 1) {
            return 1;
        }
        return min($day, self::MAX_EXECUTION_DAY);
    }

    /**
     * True on the execution day (from RUN_START_HOUR) and the CONTROL_DAYS days after it (Europe/Berlin).
     *
     * @param mixed $executionDay
     */
    public static function isRunDay(DateTimeImmutable $today, $executionDay): bool
    {
        $local = $today->setTimezone(self::timezone());
        $dayOfMonth = (int)$local->format('j');
        $first = self::normalizeExecutionDay($executionDay);
        if ($dayOfMonth === $first && (int)$local->format('G') < self::RUN_START_HOUR) {
            return false;
        }
        return $dayOfMonth >= $first && $dayOfMonth <= $first + self::CONTROL_DAYS;
    }

    /**
     * Decides which period a run on $today processes.
     *
     * - A forced period ("Leistungsmonat erzwingen") wins, but must be a finished month.
     * - Otherwise the previous month, on the execution day and the control days after it (isRunDay()).
     *
     * @return string|null period, or null when no scheduled run is due today
     * @throws InvalidArgumentException when the forced period is malformed or not finished yet
     */
    public static function resolvePeriod(DateTimeImmutable $today, $executionDay, string $forcedPeriod = '')
    {
        $forcedPeriod = trim($forcedPeriod);
        if ($forcedPeriod !== '') {
            if (!self::isValid($forcedPeriod)) {
                throw new InvalidArgumentException('Forced period must have the format YYYY-MM: ' . $forcedPeriod);
            }
            if (strcmp($forcedPeriod, self::currentPeriod($today)) >= 0) {
                throw new InvalidArgumentException('Forced period is not finished yet: ' . $forcedPeriod);
            }
            return $forcedPeriod;
        }

        if (!self::isRunDay($today, $executionDay)) {
            return null;
        }
        return self::previousPeriod($today);
    }

    /** 1.M 00:00:00 Europe/Berlin (start of the performance month) */
    public static function cycleStart(string $period): DateTimeImmutable
    {
        list($year, $month) = self::parseOrFail($period);
        return self::now()
            ->setDate($year, $month, 1)
            ->setTime(0, 0, 0);
    }

    /** 1.(M+1) 00:00:00 Europe/Berlin */
    public static function cycleEnd(string $period): DateTimeImmutable
    {
        return self::cycleStart($period)->modify('+1 month');
    }

    /** Last calendar day of the period, 00:00 Europe/Berlin (the invoice date). */
    public static function lastDay(string $period): DateTimeImmutable
    {
        return self::cycleEnd($period)->modify('-1 day');
    }

    /**
     * Invoice date of the period for generateOrderDocument() (docs/v02-design.md 6.6): the last calendar day at 12:00
     * Europe/Berlin as ISO 8601 with offset, e.g. "2026-09-30T12:00:00+02:00", "2026-10-31T12:00:00+01:00" (PL too:
     * the last calendar day). Noon keeps the date if Plenty stores UTC and is never in the repeated DST hour (aq).
     * Built from the date string and the zone identifier; no timestamp of a Europe/Berlin value is used. Never from
     * the run day.
     *
     * @throws InvalidArgumentException for an invalid period
     */
    public static function documentDate(string $period): string
    {
        return date_create(self::lastDay($period)->format('Y-m-d') . ' 12:00:00', self::timezone())->format('c');
    }

    /**
     * True if an invoice's displayDate falls on the last day of the period in Europe/Berlin (design 6.8,
     * INVOICE_DATE_WRONG otherwise). Live invoices say "2026-09-30T00:00:00+02:00". A value without offset is
     * ambiguous (UTC like parseDateTime(), or Plenty's local time): it passes only if both readings give the last day.
     *
     * @throws InvalidArgumentException for an invalid period
     */
    public static function isInvoiceDateOf(string $displayDate, string $period): bool
    {
        $expected = self::lastDay($period)->format('Y-m-d');
        $value = trim($displayDate);
        if ($value === '') {
            return false;
        }
        foreach ([self::utc(), self::timezone()] as $readAs) {
            $parsed = date_create($value, $readAs);
            if ($parsed === false || $parsed->setTimezone(self::timezone())->format('Y-m-d') !== $expected) {
                return false;
            }
        }
        return true;
    }

    public static function monthNameEn(string $period): string
    {
        list(, $month) = self::parseOrFail($period);
        return self::MONTHS_EN[$month];
    }

    public static function monthNameDe(string $period): string
    {
        list(, $month) = self::parseOrFail($period);
        return self::MONTHS_DE[$month];
    }

    public static function year(string $period): int
    {
        list($year) = self::parseOrFail($period);
        return $year;
    }

    /** "2026-09" → "09.2026" */
    public static function formatMonthYear(string $period): string
    {
        list($year, $month) = self::parseOrFail($period);
        return sprintf('%02d.%04d', $month, $year);
    }

    /**
     * Parses an ISO 8601 / W3C date-time. Strings without offset are read as UTC.
     *
     * @return DateTimeImmutable|null
     */
    public static function parseDateTime(string $value)
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $parsed = date_create($value, self::utc());
        return $parsed === false ? null : DateTimeImmutable::createFromMutable($parsed);
    }

    /**
     * @return int[]
     */
    private static function parseOrFail(string $period): array
    {
        $parsed = self::parse($period);
        if ($parsed === null) {
            throw new InvalidArgumentException('Invalid period (expected YYYY-MM): ' . $period);
        }
        return $parsed;
    }
}
