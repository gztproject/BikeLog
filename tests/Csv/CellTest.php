<?php

namespace App\Tests\Csv;

use App\Csv\Cell;
use PHPUnit\Framework\TestCase;

class CellTest extends TestCase
{
    /**
     * @dataProvider days
     */
    public function testItReadsADay(string $cell, ?string $day): void
    {
        self::assertSame($day, Cell::day($cell)?->format('Y-m-d'));
    }

    public function days(): iterable
    {
        yield ['31. 12. 2026', '2026-12-31'];
        yield ['31.12.2026', '2026-12-31'];
        yield ['1.5.2026', '2026-05-01'];
        yield ['01. 05. 2026 14:30', '2026-05-01'];
        yield ['2026-12-31', '2026-12-31'];
        yield ['2026-12-31T08:15:00', '2026-12-31'];
        yield 'no such day' => ['31. 2. 2026', null];
        yield 'here or in America' => ['1/2/2026', null];
        yield 'two figures for the year' => ['1. 2. 26', null];
        yield ['yesterday', null];
        yield ['', null];
    }

    /**
     * @dataProvider kilometres
     */
    public function testItReadsKilometres(string $cell, ?int $kilometres): void
    {
        self::assertSame($kilometres, Cell::whole($cell));
    }

    public function kilometres(): iterable
    {
        yield ['36840', 36840];
        yield ['36.840', 36840];
        yield ['36,840', 36840];
        yield ['36 840 km', 36840];
        yield ["36\u{00A0}840", 36840];
        yield ['1.236.840', 1236840];
        yield ['36840,0', 36840];
        yield ['36840.00', 36840];
        yield ['36840,5', null];
        yield ['-5', null];
        yield ['about 300', null];
        yield ['', null];
    }

    /**
     * @dataProvider decimals
     */
    public function testItReadsDecimals(string $cell, ?string $mark, ?float $number): void
    {
        self::assertSame($number, Cell::decimal($cell, $mark));
    }

    public function decimals(): iterable
    {
        yield ['12,45', null, 12.45];
        yield ['12.45', null, 12.45];
        yield 'whatever the file does, this one is clear' => ['12.45', ',', 12.45];
        yield ['12', null, 12.0];
        yield ['1.234,50 €', null, 1234.5];
        yield ['1,234.50', null, 1234.5];
        yield ['1.234.567', null, 1234567.0];
        yield ['19,90 EUR', null, 19.9];
        yield ['0,125', null, 0.125];
        yield ['-3,5', null, -3.5];
        yield ['46.056947', null, 46.056947];
        yield 'thousands or thousandths' => ['1.234', null, null];
        yield 'thousands, since the file has decimal commas' => ['1.234', ',', 1234.0];
        yield 'thousandths, since the file has decimal points' => ['1.234', '.', 1.234];
        yield 'not a number at all' => ['1.2.3,4', null, null];
        yield ['12,45,1.5', null, null];
        yield ['ten', null, null];
    }

    public function testTheFileSaysWhatStartsTheDecimals(): void
    {
        self::assertSame(',', Cell::decimalMark(['', '1.234', '12,45', 'note 3.5']));
        self::assertSame('.', Cell::decimalMark(['1.234', '12.45']));
        self::assertSame(',', Cell::decimalMark(['1.234,50']));
        self::assertNull(Cell::decimalMark(['1.234', '5']));
        self::assertNull(Cell::decimalMark(['12.45', '12,45']), 'It uses both, so neither can be relied on.');
    }

    public function testItReadsYesAndNo(): void
    {
        foreach (['da', 'DA', 'yes', '1', 'true', 'x'] as $cell) {
            self::assertTrue(Cell::yesOrNo($cell, false), $cell);
        }
        foreach (['ne', 'No', '0', 'FALSE'] as $cell) {
            self::assertFalse(Cell::yesOrNo($cell, true), $cell);
        }
        self::assertTrue(Cell::yesOrNo('', true));
        self::assertFalse(Cell::yesOrNo('', false));
        self::assertNull(Cell::yesOrNo('half', true));
    }
}
