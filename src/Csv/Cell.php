<?php

namespace App\Csv;

/**
 * Reads what stands in a cell, however a spreadsheet has written it: a day as
 * 31. 12. 2026, 31.12.2026 or 2026-12-31, and 1.234,50 € as well as 1,234.50.
 * Each answer is null when it cannot be told for sure what was meant.
 */
final class Cell
{
    private const YES = ['da', 'yes', 'y', 'd', '1', 'true', 'x', 'res', 'resnično'];
    private const NO = ['ne', 'no', 'n', '0', 'false', 'lažno'];

    /**
     * A day; a time behind it is left out. 1/2/2026 is one day here and another in America, so it is not read.
     */
    public static function day(string $cell): ?\DateTimeImmutable
    {
        $time = '(?:[ T,]+\d{1,2}:\d{2}(?::\d{2})?)?';
        if (preg_match('/^(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\.?'.$time.'$/', $cell, $part)) {
            [, $day, $month, $year] = $part;
        } elseif (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})'.$time.'$/', $cell, $part)) {
            [, $year, $month, $day] = $part;
        } else {
            return null;
        }

        return checkdate((int) $month, (int) $day, (int) $year)
            ? new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day))
            : null;
    }

    /**
     * Kilometres: 36840, 36.840, 36,840 and 36 840 km are the same.
     */
    public static function whole(string $cell): ?int
    {
        $number = self::bare($cell);
        if (preg_match('/^\d{1,3}(?:([.,])\d{3})(?:\1\d{3})*$/', $number)) {
            $number = str_replace(['.', ','], '', $number);
        }
        $number = (string) preg_replace('/[.,]0+$/', '', $number);

        return preg_match('/^\d{1,9}$/', $number) ? (int) $number : null;
    }

    /**
     * Litres, hours or euros.
     *
     * @param string|null $mark what starts the decimals in this file, when known: it decides about 1.234
     */
    public static function decimal(string $cell, ?string $mark): ?float
    {
        $number = self::bare($cell);
        if (preg_match('/^-?\d+$/', $number)) {
            return (float) $number;
        }

        // Three digits behind a single point or comma are thousands or thousandths: then the file decides.
        $mark = self::markIn($number) ?? $mark;
        if ($mark === null) {
            return null;
        }
        $thousands = $mark === ',' ? '.' : ',';
        if (! preg_match('/^-?(?:\d+|\d{1,3}(?:\\'.$thousands.'\d{3})+)(?:\\'.$mark.'\d+)?$/', $number)) {
            return null;
        }

        return (float) str_replace([$thousands, $mark], ['', '.'], $number);
    }

    /**
     * Whether a point or a comma starts the decimals in a file, going by all its numbers; null when that cannot be told.
     *
     * @param iterable<string> $cells
     */
    public static function decimalMark(iterable $cells): ?string
    {
        $seen = [];
        foreach ($cells as $cell) {
            $number = self::bare($cell);
            $mark = preg_match('/^-?\d[\d.,]*$/', $number) ? self::markIn($number) : null;
            if ($mark !== null) {
                $seen[$mark] = true;
            }
        }

        return count($seen) === 1 ? (string) array_key_first($seen) : null;
    }

    /**
     * True, false, or null when it says something else.
     */
    public static function yesOrNo(string $cell, bool $whenEmpty): ?bool
    {
        $word = mb_strtolower($cell);

        return match (true) {
            $word === '' => $whenEmpty,
            in_array($word, self::YES, true) => true,
            in_array($word, self::NO, true) => false,
            default => null,
        };
    }

    /**
     * What starts the decimals of a number, when the number itself leaves no doubt.
     */
    private static function markIn(string $number): ?string
    {
        $points = substr_count($number, '.');
        $commas = substr_count($number, ',');

        return match (true) {
            // Both: the last one starts the decimals.
            $points > 0 && $commas > 0 => strrpos($number, '.') > strrpos($number, ',') ? '.' : ',',
            // More than one of a kind stand between thousands.
            $points > 1 => ',',
            $commas > 1 => '.',
            $points + $commas === 0 => null,
            (bool) preg_match('/^-?[1-9]\d{0,2}[.,]\d{3}$/', $number) => null,
            default => $points === 1 ? '.' : ',',
        };
    }

    /**
     * The number without the unit behind it and the spaces in it.
     */
    private static function bare(string $cell): string
    {
        $cell = (string) preg_replace('/\s*(?:€|eur|km|l|h)$/iu', '', $cell);

        return (string) preg_replace('/[\s\x{00A0}\x{202F}\']/u', '', $cell);
    }
}
