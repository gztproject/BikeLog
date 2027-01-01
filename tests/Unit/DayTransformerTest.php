<?php

namespace App\Tests\Unit;

use App\Form\DataTransformer\DayTransformer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * tests/js/common/days.test.cjs holds the calendar in the browser to the same.
 */
final class DayTransformerTest extends TestCase
{
    /**
     * @dataProvider days
     */
    public function testReadsADayTheWayPeopleTypeIt(string $typed, string $day): void
    {
        self::assertSame($day.' 00:00:00', (new DayTransformer())->reverseTransform($typed)->format('Y-m-d H:i:s'));
    }

    public function days(): iterable
    {
        foreach (['1. 5. 2026', '01.05.2026', '1.5.2026', '01. 05. 2026', '1.5. 2026', ' 1. 5. 2026 ', "1.\u{A0}5.\u{A0}2026", '1. 5. 2026.', '1. 5. 26', '01.05.26'] as $typed) {
            yield $typed => [$typed, '2026-05-01'];
        }
        yield 'the last century' => ['1. 5. 98', '1998-05-01'];
        yield 'a leap day' => ['29.2.2024', '2024-02-29'];
    }

    /**
     * @dataProvider notDays
     */
    public function testRefusesWhatIsNotADay(string $typed): void
    {
        $this->expectException(TransformationFailedException::class);
        (new DayTransformer())->reverseTransform($typed);
    }

    public function notDays(): iterable
    {
        foreach (['31. 2. 2026', '29. 2. 2026', '1. 13. 2026', '0. 1. 2026', '5/1/2026', '1. 5.', '1. 5. 202', '1. 5. 20266', 'May'] as $typed) {
            yield $typed => [$typed];
        }
    }

    public function testAnEmptyFieldIsNoDayAndADayIsShownTheWayThePagesShowIt(): void
    {
        $days = new DayTransformer();
        self::assertNull($days->reverseTransform(' '));
        self::assertSame('', $days->transform(null));
        self::assertSame('5. 1. 2027', $days->transform(new \DateTime('2027-01-05')));
    }
}
