<?php

namespace App\Tests\Csv;

use App\Csv\CsvProblem;
use App\Csv\CsvTable;
use PHPUnit\Framework\TestCase;

class CsvTableTest extends TestCase
{
    public function testWhatIsWrittenIsReadBackTheSame(): void
    {
        $rows = [['31. 12. 2026', '12,45', 'Črpalka "pri Žabi"; levo'], ['1. 1. 2027', '', "two\nlines"], ['2. 1. 2027', '3', 'back\\slash']];

        $csv = CsvTable::write(['Datum', 'Gorivo (l)', 'Komentar'], $rows);

        self::assertStringStartsWith("\xEF\xBB\xBF", $csv, 'Excel takes a file without this mark for another encoding.');
        self::assertStringContainsString("Datum;\"Gorivo (l)\";Komentar\r\n", $csv);
        $table = CsvTable::read($csv);
        self::assertSame(['Datum', 'Gorivo (l)', 'Komentar'], $table->header);
        self::assertSame($rows, array_values($table->rows));
    }

    /**
     * @dataProvider files
     */
    public function testItReadsWhatSpreadsheetsWrite(string $bytes): void
    {
        $table = CsvTable::read($bytes);

        self::assertSame(['Datum', 'Števec', 'Opomba'], $table->header);
        self::assertSame(['1. 5. 2026', '12000', 'Žabče'], array_values($table->rows)[0]);
    }

    public function files(): iterable
    {
        $with = static fn (string $separator): string => implode("\n", [
            implode($separator, ['Datum', 'Števec', 'Opomba']),
            implode($separator, ['1. 5. 2026', '12000', 'Žabče']),
        ])."\n";

        yield 'semicolons' => [$with(';')];
        yield 'commas' => [$with(',')];
        yield 'tabs' => [$with("\t")];
        yield 'with the mark of UTF-8' => ["\xEF\xBB\xBF".$with(';')];
        yield 'lines of Windows' => [str_replace("\n", "\r\n", $with(';'))];
        yield 'encoding of Windows' => [iconv('UTF-8', 'CP1250', $with(';'))];
        yield 'UTF-16, the "Unicode text" of Excel' => ["\xFF\xFE".iconv('UTF-8', 'UTF-16LE', $with("\t"))];
        yield 'Excel says what the separator is' => ["sep=;\n".$with(';')];
        yield 'empty lines and spaces' => ["\n".str_replace(';', ' ; ', $with(';'))."\n;;\n"];
    }

    public function testARowHasTheNumberItHasInASpreadsheet(): void
    {
        $table = CsvTable::read("a;b\n1;2\n;\n\"two\nlines\";3\n4;5\n");

        self::assertSame([2, 4, 5], array_keys($table->rows));
        self::assertSame([3], array_keys(CsvTable::read("sep=;\na;b\n1;2\n")->rows));
    }

    /**
     * @dataProvider notFiles
     */
    public function testWhatItCannotReadItSays(string $bytes, string $text): void
    {
        $this->expectException(CsvProblem::class);
        $this->expectExceptionMessage($text);

        CsvTable::read($bytes);
    }

    public function notFiles(): iterable
    {
        yield 'nothing' => ['', 'csv.file.empty'];
        yield 'only spaces' => ["\xEF\xBB\xBF \n\n", 'csv.file.empty'];
        yield 'an Excel workbook' => ["PK\x03\x04and more", 'csv.file.workbook'];
        yield 'an old Excel workbook' => ["\xD0\xCF\x11\xE0and more", 'csv.file.workbook'];
        yield 'a picture' => ["\xFF\xD8\xFF\xE0\x00\x10JFIF", 'csv.file.notText'];
        yield 'too many rows' => ["a;b\n".str_repeat("1;2\n", CsvTable::MAX_ROWS + 1), 'csv.file.tooLong'];
    }

    public function testATextIsNeverAFormula(): void
    {
        foreach (['=HYPERLINK("http://x")', '+1', '-1', '@SUM(A1)'] as $typed) {
            self::assertSame("'".$typed, CsvTable::text($typed));
            self::assertSame($typed, CsvTable::typed(CsvTable::text($typed)));
        }
        foreach (['', 'plain', "'quoted'", '5 = 5'] as $typed) {
            self::assertSame($typed, CsvTable::text($typed));
            self::assertSame($typed, CsvTable::typed($typed));
        }
    }
}
