<?php

namespace FleekyTransferBilling\Helpers;

/**
 * CSV for the archive (spec 5.4): ";"-separated, UTF-8 with BOM, CRLF line ends, German number format (formatted by
 * the caller). fputcsv() and fopen() are not allowed in Plenty plugins, hence this builder (as in the Douglas plugin).
 *
 * Fields are quoted when they contain the separator, a quote, a line break or leading/trailing blanks. Text fields that
 * start with =, +, - or @ get a leading apostrophe so a spreadsheet does not run them as formulas; numbers go through
 * number() and are never changed.
 */
class CsvWriter
{
    const SEPARATOR = ';';
    const BOM = "\xEF\xBB\xBF";
    const EOL = "\r\n";

    /** @param mixed $value */
    public static function text($value): string
    {
        $text = self::toString($value);
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $text = "'" . $text;
        }
        return self::quote($text);
    }

    /** A value formatted by the caller (amount, id, date): only quoted if needed, never changed. */
    public static function number($value): string
    {
        return self::quote(self::toString($value));
    }

    /**
     * @param string[] $fields already encoded with text() or number()
     */
    public static function row(array $fields): string
    {
        return implode(self::SEPARATOR, $fields);
    }

    /**
     * @param string[] $rows
     */
    public static function document(array $rows): string
    {
        return self::BOM . implode(self::EOL, $rows) . self::EOL;
    }

    private static function quote(string $text): string
    {
        if (preg_match('/[;"\r\n]/', $text) || ($text !== '' && trim($text) !== $text)) {
            return '"' . str_replace('"', '""', $text) . '"';
        }
        return $text;
    }

    /** @param mixed $value */
    private static function toString($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string)$value;
        }
        return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
