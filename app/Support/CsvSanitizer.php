<?php

namespace App\Support;

class CsvSanitizer
{
    /**
     * Neutralize spreadsheet formula injection characters (=, +, -, @, tab, CR) in a single CSV cell.
     */
    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $str = (string) $value;
        if ($str === '') {
            return '';
        }

        $firstChar = $str[0];
        if (in_array($firstChar, ['=', '+', '-', '@', "\t", "\r"], true)) {
            // Allow plain negative numbers like -50000 or -12.50 without breaking numeric CSV fields
            if ($firstChar === '-' && is_numeric($str)) {
                return $str;
            }

            return "'" . $str;
        }

        return $str;
    }

    /**
     * Sanitize an entire CSV row before passing to fputcsv().
     *
     * @param array<int|string, mixed> $row
     * @return array<int|string, string>
     */
    public static function row(array $row): array
    {
        return array_map([self::class, 'cell'], $row);
    }
}
