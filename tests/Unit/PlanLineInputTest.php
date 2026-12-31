<?php

namespace App\Tests\Unit;

use App\Entity\Task\Task;
use App\ServicePlan\PlanLineInput;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * The interval of a plan line arrives as text from a form.
 */
class PlanLineInputTest extends TestCase
{
    /**
     * @dataProvider acceptedIntervals
     */
    public function testWholeNumbersAreReadTheWayPeopleWriteThem($distance, $months, ?int $expectedDistance, ?int $expectedMonths): void
    {
        [$command, $error] = PlanLineInput::read(new ParameterBag(['distance' => $distance, 'months' => $months, 'notes' => '  10W-40 ']), $this->task());

        self::assertNull($error);
        self::assertSame($expectedDistance, $command->distance);
        self::assertSame($expectedMonths, $command->months);
        self::assertSame('10W-40', $command->notes);
        self::assertTrue($command->enabled);
    }

    public function acceptedIntervals(): array
    {
        return [
            'kilometres only' => ['6000', '', 6000, null],
            'months only' => ['', '12', null, 12],
            'both' => ['6000', '12', 6000, 12],
            'a missing field' => ['6000', null, 6000, null],
            'zero means "not by this"' => ['6000', '0', 6000, null],
            'space as thousands separator' => ['6 000', '', 6000, null],
            'non-breaking space' => ["6\u{00A0}000", '', 6000, null],
            'point as thousands separator' => ['6.000', '', 6000, null],
            'comma as thousands separator' => ['24,000', '', 24000, null],
            'two groups' => ['1.000.000', '', 1000000, null],
            'surrounding spaces' => ['  800 ', ' 6 ', 800, 6],
            'the longest allowed' => ['1000000', '600', 1000000, 600],
        ];
    }

    /**
     * @dataProvider refusedIntervals
     */
    public function testAnythingElseIsRefusedWithAReason($distance, $months, string $expectedError): void
    {
        [$command, $error] = PlanLineInput::read(new ParameterBag(['distance' => $distance, 'months' => $months]), $this->task());

        self::assertNull($command);
        self::assertSame($expectedError, $error);
    }

    public function refusedIntervals(): array
    {
        return [
            'nothing at all' => ['', '', 'flash.servicePlan.intervalRequired'],
            'only zeros' => ['0', '0', 'flash.servicePlan.intervalRequired'],
            'a fraction with a point' => ['6000.5', '', 'flash.servicePlan.intervalInvalid'],
            'a fraction with a comma' => ['6,5', '', 'flash.servicePlan.intervalInvalid'],
            'a separator in the wrong place' => ['60.00', '', 'flash.servicePlan.intervalInvalid'],
            'a trailing separator' => ['6000.', '', 'flash.servicePlan.intervalInvalid'],
            'negative' => ['-6000', '', 'flash.servicePlan.intervalInvalid'],
            'text' => ['often', '', 'flash.servicePlan.intervalInvalid'],
            'a unit typed in' => ['6000 km', '', 'flash.servicePlan.intervalInvalid'],
            'exponent' => ['6e3', '', 'flash.servicePlan.intervalInvalid'],
            'a list' => [['6000'], '', 'flash.servicePlan.intervalInvalid'],
            'months as a fraction' => ['', '1.5', 'flash.servicePlan.intervalInvalid'],
            'too far' => ['1000001', '', 'flash.servicePlan.intervalTooLong'],
            'too many months' => ['', '601', 'flash.servicePlan.intervalTooLong'],
            'absurdly long number' => ['99999999999999999999', '', 'flash.servicePlan.intervalInvalid'],
        ];
    }

    public function testNotesHaveALimit(): void
    {
        [$command, $error] = PlanLineInput::read(new ParameterBag(['distance' => '6000', 'notes' => str_repeat('ž', 1025)]), $this->task());
        self::assertNull($command);
        self::assertSame('flash.servicePlan.notesTooLong', $error);

        [$command, $error] = PlanLineInput::read(new ParameterBag(['distance' => '6000', 'notes' => str_repeat('ž', 1024)]), $this->task());
        self::assertNull($error);
        self::assertSame(1024, mb_strlen($command->notes));
    }

    private function task(): Task
    {
        return $this->getMockBuilder(Task::class)->disableOriginalConstructor()->getMock();
    }
}
