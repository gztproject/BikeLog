<?php

namespace App\Tests\Due;

use App\Entity\Bike\Bike;
use App\Entity\Bike\CreateBikeCommand;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderCommand;
use App\Entity\Reminder\ReminderDoneCommand;
use App\Entity\User\User;
use PHPUnit\Framework\TestCase;

/**
 * A reminder: what it accepts, how it moves on when it is done, and what it has cost.
 */
class ReminderTest extends TestCase
{
    public function testAReminderIsDueOnADateAtAnOdometerReadingOrBoth(): void
    {
        $bike = $this->bike();

        $byDate = $this->remind($bike, '  Registration ', '2027-03-15');
        self::assertSame('Registration', $byDate->getTitle());
        self::assertSame('2027-03-15', $byDate->getDueDate()->format('Y-m-d'));
        self::assertNull($byDate->getDueOdometer());
        self::assertSame(30, $byDate->getWarnDays());
        self::assertTrue($byDate->isActive());
        self::assertCount(1, $bike->getReminders());

        $byOdometer = $this->remind($bike, 'Valve check', null, 40000);
        self::assertNull($byOdometer->getDueDate());
        self::assertSame(40000, $byOdometer->getDueOdometer());

        $both = $this->remind($bike, 'Timing belt', '2029-01-01', 120000);
        self::assertSame(['2029-01-01', 120000], [$both->getDueDate()->format('Y-m-d'), $both->getDueOdometer()]);
    }

    /**
     * @dataProvider refusedReminders
     */
    public function testAReminderThatMakesNoSenseIsRefused(callable $change, string $expectedMessage): void
    {
        $command = $this->command('Registration', '2027-03-15');
        $change($command);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);
        $this->bike()->createReminder($command, $this->user());
    }

    public function refusedReminders(): array
    {
        return [
            'no title' => [static function (ReminderCommand $c): void { $c->title = '   '; }, 'needs a title'],
            'neither date nor odometer' => [static function (ReminderCommand $c): void { $c->dueDate = null; }, 'needs a due date, an odometer reading, or both'],
            'a repeat without a date' => [static function (ReminderCommand $c): void { $c->dueDate = null; $c->dueOdometer = 40000; $c->repeatEvery = 1; }, 'needs a due date to repeat from'],
            'a repeat of a century' => [static function (ReminderCommand $c): void { $c->repeatEvery = 100; $c->repeatUnit = Reminder::UNIT_YEARS; }, 'too long between two reminders'],
            'a negative odometer' => [static function (ReminderCommand $c): void { $c->dueOdometer = -5; }, 'out of range'],
            'an odometer that is not a number' => [static function (ReminderCommand $c): void { $c->dueOdometer = '12 000'; }, 'must be a whole number'],
            'a warning of two years' => [static function (ReminderCommand $c): void { $c->warnDays = 730; }, 'between 0 and 365 days'],
            'a title of a page' => [static function (ReminderCommand $c): void { $c->title = str_repeat('x', 256); }, 'at most 255 characters'],
            'notes of a book' => [static function (ReminderCommand $c): void { $c->notes = str_repeat('x', 1025); }, 'at most 1024 characters'],
        ];
    }

    public function testRepeatIsKeptInMonthsAndShownInYearsWhenItIsWholeYears(): void
    {
        $bike = $this->bike();

        $yearly = $this->remind($bike, 'Registration', '2027-03-15', null, 1, Reminder::UNIT_YEARS);
        self::assertSame(12, $yearly->getRepeatMonths());
        $shown = ReminderCommand::fromReminder($yearly);
        self::assertSame([1, Reminder::UNIT_YEARS], [$shown->repeatEvery, $shown->repeatUnit]);

        $halfYearly = $this->remind($bike, 'Vignette', '2027-01-31', null, 6, Reminder::UNIT_MONTHS);
        self::assertSame(6, $halfYearly->getRepeatMonths());
        $shown = ReminderCommand::fromReminder($halfYearly);
        self::assertSame([6, Reminder::UNIT_MONTHS], [$shown->repeatEvery, $shown->repeatUnit]);

        $once = $this->remind($bike, 'Sell the old tyres', '2027-01-31', null, 0);
        self::assertNull($once->getRepeatMonths());
        self::assertNull(ReminderCommand::fromReminder($once)->repeatEvery);
    }

    /**
     * @dataProvider nextDueDates
     */
    public function testTheNextDateStaysOnItsDayOfTheYearHoweverLateItWasDone(string $due, int $every, string $unit, string $doneOn, string $expectedNext): void
    {
        $reminder = $this->remind($this->bike(), 'Registration', $due, null, $every, $unit);

        self::assertSame($expectedNext, $reminder->suggestNextDueDate(new \DateTimeImmutable($doneOn))->format('Y-m-d'));
    }

    public function nextDueDates(): array
    {
        return [
            'done a few days early' => ['2026-03-15', 1, Reminder::UNIT_YEARS, '2026-03-10', '2027-03-15'],
            'done on the day' => ['2026-03-15', 1, Reminder::UNIT_YEARS, '2026-03-15', '2027-03-15'],
            'done three weeks late' => ['2026-03-15', 1, Reminder::UNIT_YEARS, '2026-04-05', '2027-03-15'],
            'forgotten for two years' => ['2026-03-15', 1, Reminder::UNIT_YEARS, '2028-05-01', '2029-03-15'],
            'done a whole year early' => ['2026-03-15', 1, Reminder::UNIT_YEARS, '2025-03-01', '2027-03-15'],
            'every two years' => ['2026-06-30', 2, Reminder::UNIT_YEARS, '2026-06-20', '2028-06-30'],
            'every six months' => ['2026-08-31', 6, Reminder::UNIT_MONTHS, '2026-08-31', '2027-02-28'],
            'monthly from the 31st' => ['2027-01-31', 1, Reminder::UNIT_MONTHS, '2027-01-31', '2027-02-28'],
            'yearly from a leap day' => ['2028-02-29', 1, Reminder::UNIT_YEARS, '2028-02-29', '2029-02-28'],
            'four years on from a leap day' => ['2028-02-29', 4, Reminder::UNIT_YEARS, '2028-02-29', '2032-02-29'],
        ];
    }

    public function testAReminderThatDoesNotRepeatHasNoNextDate(): void
    {
        $reminder = $this->remind($this->bike(), 'Sell the old tyres', '2027-01-31');

        self::assertNull($reminder->suggestNextDueDate(new \DateTimeImmutable('2027-01-31')));
    }

    public function testDoneWithANextDateMovesItOnAndKeepsTheCost(): void
    {
        $bike = $this->bike();
        $reminder = $this->remind($bike, 'Registration', '2026-03-15', null, 1, Reminder::UNIT_YEARS);

        $done = new ReminderDoneCommand();
        $done->date = new \DateTimeImmutable('2026-03-10 14:30');
        $done->cost = '85.5';
        $done->odometer = 12500;
        $done->notes = ' paid at the counter ';
        $done->nextDueDate = $reminder->suggestNextDueDate($done->date);
        $event = $reminder->markDone($done, $this->user());

        self::assertTrue($reminder->isActive());
        self::assertSame('2027-03-15', $reminder->getDueDate()->format('Y-m-d'));
        self::assertSame(12, $reminder->getRepeatMonths());
        self::assertSame(['2026-03-10', 85.5, 12500, 'paid at the counter'], [$event->getDate()->format('Y-m-d'), $event->getCost(), $event->getOdometer(), $event->getNotes()]);
        self::assertSame($event, $reminder->getLastEvent());

        $again = new ReminderDoneCommand();
        $again->date = new \DateTimeImmutable('2027-03-20');
        $again->cost = 90;
        $again->nextDueDate = $reminder->suggestNextDueDate($again->date);
        $reminder->markDone($again, $this->user());

        self::assertSame('2028-03-15', $reminder->getDueDate()->format('Y-m-d'));
        self::assertCount(2, $reminder->getEvents());
        self::assertSame(175.5, $reminder->getTotalCost());
        self::assertSame('2027-03-20', $reminder->getLastEvent()->getDate()->format('Y-m-d'));
        self::assertSame(175.5, $bike->getTotalOtherCosts());
        self::assertSame(175.5, $bike->getTotalRunningCosts(), 'no fuel and no maintenance on this one');
    }

    public function testDoneWithoutANextDateFinishesItAndSavingItAgainMakesItDue(): void
    {
        $bike = $this->bike();
        $reminder = $this->remind($bike, 'Technical inspection', '2026-06-01', 30000);

        $done = new ReminderDoneCommand();
        $done->date = new \DateTimeImmutable('2026-05-28');
        $reminder->markDone($done, $this->user());

        self::assertFalse($reminder->isActive());
        self::assertSame('2026-05-28', $reminder->getCompletedOn()->format('Y-m-d'));
        self::assertSame(0.0, $reminder->getTotalCost(), 'no cost given is no cost');
        self::assertSame('2026-06-01', $reminder->getDueDate()->format('Y-m-d'), 'what it was due on stays readable');

        $reminder->update($this->command('Technical inspection', '2028-06-01'), $this->user());
        self::assertTrue($reminder->isActive());
        self::assertNull($reminder->getCompletedOn());
        self::assertNull($reminder->getDueOdometer());
        self::assertCount(1, $reminder->getEvents(), 'the record of the first time stays');
    }

    public function testTheNextTimeCanBeAnOdometerReadingOnly(): void
    {
        $reminder = $this->remind($this->bike(), 'Valve check', '2026-06-01', 40000, 2, Reminder::UNIT_YEARS);

        $done = new ReminderDoneCommand();
        $done->date = new \DateTimeImmutable('2026-05-28');
        $done->nextDueOdometer = 80000;
        $reminder->markDone($done, $this->user());

        self::assertTrue($reminder->isActive());
        self::assertNull($reminder->getDueDate());
        self::assertSame(80000, $reminder->getDueOdometer());
        self::assertNull($reminder->getRepeatMonths(), 'without a date there is nothing to repeat from');
    }

    /**
     * @dataProvider refusedDone
     */
    public function testDoneNeedsADayAndASensibleCost(callable $change, string $expectedMessage): void
    {
        $reminder = $this->remind($this->bike(), 'Registration', '2026-03-15');
        $done = new ReminderDoneCommand();
        $done->date = new \DateTimeImmutable('2026-03-10');
        $change($done);

        try {
            $reminder->markDone($done, $this->user());
            self::fail('It was accepted.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString($expectedMessage, $exception->getMessage());
        }

        self::assertTrue($reminder->isActive(), 'a refused "done" changes nothing');
        self::assertCount(0, $reminder->getEvents());
        self::assertSame('2026-03-15', $reminder->getDueDate()->format('Y-m-d'));
    }

    public function refusedDone(): array
    {
        return [
            'no day' => [static function (ReminderDoneCommand $c): void { $c->date = null; }, 'on which day'],
            'a negative cost' => [static function (ReminderDoneCommand $c): void { $c->cost = -1; }, 'zero or more'],
            'a cost that is not a number' => [static function (ReminderDoneCommand $c): void { $c->cost = 'free'; }, 'zero or more'],
            'a cost beyond the column' => [static function (ReminderDoneCommand $c): void { $c->cost = 100000000; }, 'zero or more'],
            'an odometer out of range' => [static function (ReminderDoneCommand $c): void { $c->odometer = 10000000; }, 'out of range'],
            'a next odometer that is not a number' => [static function (ReminderDoneCommand $c): void { $c->nextDueOdometer = 'soon'; }, 'must be a whole number'],
        ];
    }

    public function testARemovedReminderNoLongerCounts(): void
    {
        $bike = $this->bike();
        $reminder = $this->remind($bike, 'Insurance', '2026-03-15', null, 1, Reminder::UNIT_YEARS);
        $done = new ReminderDoneCommand();
        $done->date = new \DateTimeImmutable('2026-03-10');
        $done->cost = 300;
        $done->nextDueDate = new \DateTimeImmutable('2027-03-15');
        $reminder->markDone($done, $this->user());
        self::assertSame(300.0, $bike->getTotalOtherCosts());

        $bike->removeReminder($reminder);

        self::assertCount(0, $bike->getReminders());
        self::assertSame(0.0, $bike->getTotalOtherCosts());
    }

    private function remind(Bike $bike, string $title, ?string $dueDate, ?int $dueOdometer = null, ?int $repeatEvery = null, string $repeatUnit = Reminder::UNIT_YEARS): Reminder
    {
        $command = $this->command($title, $dueDate, $dueOdometer);
        $command->repeatEvery = $repeatEvery;
        $command->repeatUnit = $repeatUnit;

        return $bike->createReminder($command, $this->user());
    }

    private function command(string $title, ?string $dueDate, ?int $dueOdometer = null): ReminderCommand
    {
        $command = new ReminderCommand();
        $command->title = $title;
        $command->dueDate = $dueDate === null ? null : new \DateTimeImmutable($dueDate);
        $command->dueOdometer = $dueOdometer;

        return $command;
    }

    private function bike(): Bike
    {
        $command = new CreateBikeCommand();
        $command->nickname = 'Family car';
        $command->kind = Bike::KIND_CAR;
        $command->purchasePrice = 9500;
        $command->purchaseOdometer = 9200;
        $command->purchaseDate = new \DateTime('2025-01-01');
        $command->year = 2024;
        $command->vin = '';
        $command->pictureFilename = '';

        return new Bike($command, $this->user());
    }

    private function user(): User
    {
        return $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
    }
}
