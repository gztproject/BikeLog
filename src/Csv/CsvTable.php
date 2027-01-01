<?php

namespace App\Csv;

/**
 * A table in a CSV file: its headings, and its rows by their number in a
 * spreadsheet, where the headings are row 1.
 *
 * It is written the way a spreadsheet in Slovenian reads it without asking:
 * UTF-8 with a mark that says so, and a semicolon between the cells. What
 * comes back from a spreadsheet can be different, so a comma or a tab, UTF-16
 * and the Windows encoding for Central Europe are read as well.
 */
final class CsvTable
{
    public const MAX_ROWS = 2000;

    private const BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    /** A text that starts with one of these would be worked out as a formula. */
    private const FORMULA = '=+-@';

    /**
     * @param list<string>             $header
     * @param array<int, list<string>> $rows
     */
    private function __construct(public readonly array $header, public readonly array $rows)
    {
    }

    /**
     * @param list<string>           $header
     * @param iterable<list<string>> $rows
     */
    public static function write(array $header, iterable $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, self::BYTE_ORDER_MARK);
        fputcsv($stream, $header, ';', '"', '', "\r\n");
        foreach ($rows as $row) {
            fputcsv($stream, $row, ';', '"', '', "\r\n");
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * Something that was typed in, for a cell: never a formula.
     */
    public static function text(string $text): string
    {
        return $text !== '' && str_contains(self::FORMULA, $text[0]) ? "'".$text : $text;
    }

    /**
     * What text() made of it, back to what was typed in.
     */
    public static function typed(string $cell): string
    {
        return strlen($cell) > 1 && $cell[0] === "'" && str_contains(self::FORMULA, $cell[1]) ? substr($cell, 1) : $cell;
    }

    /**
     * @throws CsvProblem
     */
    public static function read(string $bytes): self
    {
        $text = str_replace(["\r\n", "\r"], "\n", self::decode($bytes));

        $number = 0;
        $separator = null;
        // Excel's own way to say what stands between the cells.
        if (preg_match('/^sep=(.)\n/i', $text, $match)) {
            $separator = $match[1];
            $text = substr($text, strlen($match[0]));
            $number = 1;
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $text);
        rewind($stream);

        $header = null;
        $rows = [];
        $separator ??= self::separator($text);
        while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
            ++$number;
            $cells = array_map(static fn (?string $cell): string => self::trim((string) $cell), $cells);
            if (implode('', $cells) === '') {
                continue;
            }
            if ($header === null) {
                $header = $cells;
                continue;
            }
            $rows[$number] = $cells;
            if (count($rows) > self::MAX_ROWS) {
                throw new CsvProblem('csv.file.tooLong', ['%rows%' => (string) self::MAX_ROWS]);
            }
        }
        fclose($stream);

        if ($header === null) {
            throw new CsvProblem('csv.file.empty');
        }

        return new self($header, $rows);
    }

    /**
     * @throws CsvProblem
     */
    private static function decode(string $bytes): string
    {
        // An Excel workbook is a ZIP archive, an older one a compound file.
        if (str_starts_with($bytes, "PK\x03\x04") || str_starts_with($bytes, "\xD0\xCF\x11\xE0")) {
            throw new CsvProblem('csv.file.workbook');
        }

        foreach (["\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'] as $mark => $encoding) {
            if (str_starts_with($bytes, $mark)) {
                $bytes = (string) @iconv($encoding, 'UTF-8', substr($bytes, 2));
            }
        }
        if (str_starts_with($bytes, self::BYTE_ORDER_MARK)) {
            $bytes = substr($bytes, strlen(self::BYTE_ORDER_MARK));
        }
        if (! preg_match('//u', $bytes)) {
            $bytes = (string) @iconv('CP1250', 'UTF-8', $bytes);
        }
        if (trim($bytes) === '') {
            throw new CsvProblem('csv.file.empty');
        }
        if (str_contains($bytes, "\0")) {
            throw new CsvProblem('csv.file.notText');
        }

        return $bytes;
    }

    /**
     * What stands between the cells: the one of the three that the headings have most of.
     */
    private static function separator(string $text): string
    {
        $headings = (string) preg_replace('/"[^"]*"/', '', strtok(ltrim($text), "\n") ?: '');
        $counts = [];
        foreach ([';', "\t", ','] as $separator) {
            $counts[$separator] = substr_count($headings, $separator);
        }

        return (string) array_search(max($counts), $counts, true);
    }

    private static function trim(string $cell): string
    {
        return (string) preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $cell);
    }
}
