<?php

namespace FleekyTransferBilling\Helpers;

/**
 * Tolerant parsing of plugin configuration values.
 *
 * ConfigRepository::get() returns strings in practice; the exact representation of checkBox and
 * inputNumber values is not documented (UNVERIFIED), so every reader accepts the plausible variants.
 */
class ConfigValue
{
    /**
     * checkBox: "true", "1", 1, true → true; "false", "0", 0, false, "", null → false; anything else → $default.
     *
     * @param mixed $value
     */
    public static function bool($value, bool $default = false): bool
    {
        if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
            return true;
        }
        if ($value === false || $value === 0 || $value === '0' || $value === 'false' || $value === '' || $value === null) {
            return false;
        }
        return $default;
    }

    /** @param mixed $value */
    public static function string($value, string $default = ''): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_int($value) || is_float($value)) {
            return trim((string)$value);
        }
        return $default;
    }

    /**
     * Positive integer ID ("2480", 2480, " 2480 "), or null if empty/invalid.
     *
     * @param mixed $value
     * @return int|null
     */
    public static function positiveInt($value)
    {
        $text = self::string($value);
        if (!preg_match('/^\d{1,18}$/', $text)) {
            return null;
        }
        $int = (int)$text;
        return $int > 0 ? $int : null;
    }

    /** @param mixed $value */
    public static function int($value, int $default): int
    {
        $text = self::string($value);
        return preg_match('/^-?\d{1,18}$/', $text) ? (int)$text : $default;
    }

    /**
     * Plenty referrer IDs may carry a sub-referrer decimal ("152.01"). Returns a canonical
     * string ("152.01", "4") or null if empty/invalid.
     *
     * @param mixed $value
     * @return string|null
     */
    public static function referrerId($value)
    {
        $text = str_replace(',', '.', self::string($value));
        if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $text)) {
            return null;
        }
        return self::canonicalDecimal($text);
    }

    /**
     * "152.10" → "152.1", "4.00" → "4", 152.01 → "152.01". Used to compare referrer IDs from config and orders.
     *
     * @param mixed $value
     */
    public static function canonicalDecimal($value): string
    {
        if (is_float($value) || is_int($value)) {
            $value = number_format((float)$value, 2, '.', '');
        }
        $text = self::string($value);
        if (strpos($text, '.') !== false) {
            $text = rtrim(rtrim($text, '0'), '.');
        }
        $integer = $text;
        $fraction = '';
        $dot = strpos($text, '.');
        if ($dot !== false) {
            $integer = substr($text, 0, $dot);
            $fraction = substr($text, $dot);
        }
        $integer = ltrim($integer, '0');
        return ($integer === '' ? '0' : $integer) . $fraction;
    }

    /**
     * Splits "a@x.de, b@y.de; c@z.de" into valid and invalid addresses (order kept, duplicates removed).
     *
     * @param mixed $value
     * @return array{valid: string[], invalid: string[]}
     */
    public static function emailList($value): array
    {
        $valid = [];
        $invalid = [];
        foreach (preg_split('/[,;\s]+/', self::string($value)) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (filter_var($part, FILTER_VALIDATE_EMAIL) === false) {
                $invalid[] = $part;
            } elseif (!in_array(strtolower($part), array_map('strtolower', $valid), true)) {
                $valid[] = $part;
            }
        }
        return ['valid' => $valid, 'invalid' => $invalid];
    }

    /**
     * For logs: "kostenrechnungen0021@douglas.de" → "ko***@douglas.de"; text without "@" keeps two characters.
     * An address this function already masked (a local part of at most two characters followed by "***") is returned
     * unchanged, so a log context masked twice (maskEmailsDeep() over maskEmails() output, BillingRunner diagnoseSummary)
     * keeps "r***@roaldchristoph.com" instead of "r****@…" (review 2 #6).
     */
    public static function maskEmail(string $value): string
    {
        $at = strrpos($value, '@');
        if ($at === false) {
            return mb_substr($value, 0, 2) . '***';
        }
        $local = substr($value, 0, $at);
        if (preg_match('/^[^*]{0,2}\*{3}$/u', $local) === 1) {
            return $value;
        }
        return mb_substr($local, 0, mb_strlen($local) > 2 ? 2 : 1) . '***' . substr($value, $at);
    }

    /**
     * @param string[] $values
     * @return string[]
     */
    public static function maskEmails(array $values): array
    {
        return array_map([self::class, 'maskEmail'], $values);
    }

    /**
     * Masks every e-mail address in the string values of a log context, at any depth (order and preview dumps can
     * contain addresses, docs/v02-design.md 7): "max.mustermann@douglas.de" → "ma***@douglas.de", also inside longer
     * text. Keys, numbers and texts without an address stay as they are, and so do addresses masked before
     * ("r***@roaldchristoph.com", maskEmail()). A text that cannot be scanned (invalid UTF-8) but contains "@" is
     * masked as a whole.
     */
    public static function maskEmailsDeep(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::maskEmailsDeep($value);
            } elseif (is_string($value) && strpos($value, '@') !== false) {
                $data[$key] = self::maskEmailsInText($value);
            }
        }
        return $data;
    }

    private static function maskEmailsInText(string $text): string
    {
        if (filter_var(trim($text), FILTER_VALIDATE_EMAIL) !== false) {
            return self::maskEmail(trim($text));
        }
        // Local parts of 3+ characters keep two, shorter ones keep one, as maskEmail() does; the domain needs a dot.
        $local = '[\p{L}\p{N}._%+\-]';
        $masked = preg_replace([
            '/(?<!' . $local . ')(' . $local . '{2})' . $local . '+@(?=[\p{L}\p{N}\-]+\.)/u',
            '/(?<!' . $local . ')(' . $local . ')' . $local . '?@(?=[\p{L}\p{N}\-]+\.)/u',
        ], '$1***@', $text);
        return is_string($masked) ? $masked : self::maskEmail($text);
    }

    /** @param mixed $value */
    public static function email($value): string
    {
        $list = self::emailList($value);
        return count($list['valid']) === 1 && count($list['invalid']) === 0 ? $list['valid'][0] : '';
    }
}
