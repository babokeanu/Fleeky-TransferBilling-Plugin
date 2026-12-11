<?php

namespace FleekyTransferBilling\Helpers;

use InvalidArgumentException;

/**
 * All money is handled as integer cents to avoid float drift.
 *
 * Note: Plenty only allows a whitelist of native PHP functions in plugin code (tools/plenty/allowed-functions.txt);
 * abs(), intdiv() and var_export() are not on it, hence the small helpers below.
 */
class MoneyFormatter
{
    public static function absInt(int $value): int
    {
        return $value < 0 ? -$value : $value;
    }

    /** Integer division for a non-negative dividend and positive divisor (intdiv() is not allowed in Plenty). */
    public static function divFloor(int $dividend, int $divisor): int
    {
        return (int)(($dividend - $dividend % $divisor) / $divisor);
    }

    /**
     * Integer division rounded half away from zero (commercial rounding), for any sign of the dividend and a positive
     * divisor: 41175/100 → 412 (411.75), 41149/100 → 411, -2/4 → -1 (−0.5 away from zero).
     *
     * @throws \InvalidArgumentException if the divisor is not positive
     */
    public static function divRound(int $dividend, int $divisor): int
    {
        if ($divisor <= 0) {
            throw new \InvalidArgumentException('Divisor must be positive: ' . $divisor);
        }
        $abs = self::absInt($dividend);
        $quotient = self::divFloor($abs, $divisor);
        if (($abs % $divisor) * 2 >= $divisor) {
            $quotient++;
        }
        return $dividend < 0 ? -$quotient : $quotient;
    }

    /**
     * Converts an API amount (JSON number or numeric string with "." decimal separator) to cents.
     * Rounds half away from zero.
     *
     * @param int|float|string $amount
     * @throws InvalidArgumentException for non-numeric input
     */
    public static function toCents($amount): int
    {
        if (is_int($amount)) {
            return $amount * 100;
        }
        if (is_string($amount)) {
            $amount = trim($amount);
        }
        if (!is_numeric($amount)) {
            throw new InvalidArgumentException('Amount is not numeric: ' . json_encode($amount));
        }
        // round() to 2 decimals first: PHP pre-rounds, so 1234.565 → 1234.57 as written in the source data.
        return (int)round(round((float)$amount, 2) * 100);
    }

    /** Largest absolute amount toTenThousandths() accepts: 10^11, so value × 10000 stays exact in a float. */
    const MAX_TEN_THOUSANDTHS_AMOUNT = 100000000000;

    /**
     * Converts an API price with up to four decimals (Plenty numberOfDecimals 4, e.g. priceOriginalNet 9106.2521) to
     * an integer number of ten-thousandths, (int)round($value * 10000), so the totals check compares exactly
     * (docs/v02-design.md 6.5).
     *
     * @param int|float|string $value
     * @throws InvalidArgumentException for non-numeric input, NAN, INF or more than MAX_TEN_THOUSANDTHS_AMOUNT
     */
    public static function toTenThousandths($value): int
    {
        if (is_string($value)) {
            $value = trim($value);
        }
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new InvalidArgumentException('Amount is not numeric: ' . json_encode($value));
        }
        $float = (float)$value;
        // Written as a positive range check, so NAN (all comparisons false) is refused too.
        if (!($float >= -self::MAX_TEN_THOUSANDTHS_AMOUNT && $float <= self::MAX_TEN_THOUSANDTHS_AMOUNT)) {
            throw new InvalidArgumentException('Amount out of range: ' . json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
        return (int)round($float * 10000);
    }

    /**
     * Parses a user-entered amount, accepting German ("1.234,56") and plain ("1234.56") notation.
     *
     * @throws InvalidArgumentException
     */
    public static function parseUserAmountToCents(string $value): int
    {
        $value = str_replace([' ', "\u{00A0}", '€'], '', trim($value));
        if (strpos($value, ',') !== false) {
            $value = str_replace(['.', ','], ['', '.'], $value);
        }
        return self::toCents($value);
    }

    /** 123456 → "1.234,56", -5 → "-0,05" */
    public static function formatGerman(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = self::absInt($cents);
        return $sign . number_format(self::divFloor($abs, 100), 0, ',', '.') . ',' . sprintf('%02d', $abs % 100);
    }

    /** 123456 → "1234.56" (machine format for logs and Plenty payloads) */
    public static function formatPlain(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = self::absInt($cents);
        return $sign . self::divFloor($abs, 100) . '.' . sprintf('%02d', $abs % 100);
    }

    /** Float value for APIs that require a number. Exact for cent values. */
    public static function toFloat(int $cents): float
    {
        return (float)self::formatPlain($cents);
    }
}
