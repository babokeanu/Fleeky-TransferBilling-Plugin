<?php

namespace FleekyTransferBilling\Helpers;

/**
 * Transfer price and amounts (spec 5.3), all in integers, never with float sums.
 *
 * - Net unit price = sales price gross ÷ (1 + VAT), rounded commercially to the cent (as elastic_sync:
 *   4.8999 → 4.12; 44.99 → 37.81; 65.45 → 55.00). A sales price stored net is only rounded to the cent.
 * - Transfer price per piece = net unit price × (100 − discount) %, not rounded, kept in ten-thousandths of a euro
 *   (2.06 → 20600; 18.905 → 189050). With an integer percentage this is exact.
 * - Line amount = quantity × transfer price (ten-thousandths); the month total is the sum of the lines, rounded to the
 *   cent only once at the end.
 *
 * Unit names: "Cents" = 1/100 €, "TT" = ten-thousandths = 1/10000 € (1/100 cent).
 */
class TransferPricing
{
    /** TT per cent */
    const TT_PER_CENT = 100;

    /**
     * Net unit price in cents from a sales price (Plenty float with up to 4 decimals).
     *
     * @param int|float|string $salesPrice
     * @throws \InvalidArgumentException for a non-numeric price
     */
    public static function netCents($salesPrice, bool $isGross, int $taxPercent): int
    {
        $tt = MoneyFormatter::toTenThousandths($salesPrice);
        if (!$isGross) {
            return MoneyFormatter::divRound($tt, self::TT_PER_CENT);
        }
        // cents = tt / 100 / (1 + tax/100) = tt × 100 / (100 × (100 + tax))
        return MoneyFormatter::divRound($tt * 100, 100 * (100 + $taxPercent));
    }

    /** Transfer price per piece in TT: net cents × (100 − discount) (exact). */
    public static function unitTT(int $netCents, int $discountPercent): int
    {
        return $netCents * (100 - $discountPercent);
    }

    public static function lineTT(int $quantity, int $unitTT): int
    {
        return $quantity * $unitTT;
    }

    /** The month total: sum of line amounts in TT, rounded commercially to cents once (also for negative sums). */
    public static function totalCents(array $lineTTs): int
    {
        $sum = 0;
        foreach ($lineTTs as $tt) {
            $sum += (int)$tt;
        }
        return MoneyFormatter::divRound($sum, self::TT_PER_CENT);
    }

    /** VAT in cents on a net amount in cents (spec 5.3: net order, gross = net × 1.19). */
    public static function vatCents(int $netCents, int $taxPercent): int
    {
        return MoneyFormatter::divRound($netCents * $taxPercent, 100);
    }

    /**
     * Quantity as a whole number; null for anything else (fractions, negatives, non-numbers).
     *
     * @param mixed $quantity
     * @return int|null
     */
    public static function wholeQuantity($quantity)
    {
        if (!is_int($quantity) && !is_float($quantity) && !(is_string($quantity) && is_numeric($quantity))) {
            return null;
        }
        $value = (float)$quantity;
        if (!($value >= 0 && $value <= 1000000000) || floor($value) !== $value) {
            return null;
        }
        return (int)$value;
    }

    /**
     * German amount with at least 2 and at most 4 decimals: 20600 → "2,06", 189050 → "18,905", 123456789 → "12.345,6789",
     * -189050 → "-18,905".
     */
    public static function formatTT(int $tt): string
    {
        $sign = $tt < 0 ? '-' : '';
        $abs = MoneyFormatter::absInt($tt);
        $euros = MoneyFormatter::divFloor($abs, 10000);
        $fraction = rtrim(sprintf('%04d', $abs % 10000), '0');
        if (strlen($fraction) < 2) {
            $fraction = str_pad($fraction, 2, '0');
        }
        return $sign . number_format($euros, 0, ',', '.') . ',' . $fraction;
    }

    /** Machine format with 4 decimals for JSON and logs: 189050 → "18.9050". */
    public static function plainTT(int $tt): string
    {
        $sign = $tt < 0 ? '-' : '';
        $abs = MoneyFormatter::absInt($tt);
        return $sign . MoneyFormatter::divFloor($abs, 10000) . '.' . sprintf('%04d', $abs % 10000);
    }
}
