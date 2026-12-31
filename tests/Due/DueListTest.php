<?php

namespace App\Tests\Due;

use App\Due\DueItem;
use App\Due\DueList;
use App\Due\VehicleDue;
use App\Due\PlanStatusCalculator;
use App\Entity\Bike\Bike;
use App\Entity\Bike\CreateBikeCommand;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\MaintenanceTask\CreateMaintenanceTaskCommand;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderCommand;
use App\Entity\Reminder\ReminderDoneCommand;
use App\Entity\ServicePlan\PlanLineCommand;
use App\Entity\Task\CreateTaskCommand;
use App\Entity\Task\Task;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;

/**
 * One list of what is due: the followed service tasks and the reminders of a
 * vehicle, judged on a given day and ordered by urgency.
 */
class DueListTest extends TestCase
{
    private const TODAY = '2026-01-01';

    /**
     * @dataProvider reminderDates
     */
    public function testAReminderIsDueSoonInsideItsWarningAndOverdueAfterItsDate(string $dueDate, int $warnDays, string $expectedStatus, int $expectedDays): void
    {
        $bike = $this->bike();
        $this->remind($bike, 'Registration', $dueDate, null, $warnDays);

        $item = $this->only($bike);

        self::assertTrue($item->isReminder());
        self::assertSame($expectedStatus, $item->status);
        self::assertSame('time', $item->dueBy);
        self::assertSame($expectedDays, $item->remainingDays);
        self::assertSame($expectedDays, $item->estimatedDays);
        self::assertNull($item->remainingDistance);
        self::assertSame($expectedStatus !== 'ok', $item->needsAttention());
    }

    public function reminderDates(): array
    {
        return [
            'well ahead' => ['2026-03-01', 30, 'ok', 59],
            'one day before the warning' => ['2026-02-01', 30, 'ok', 31],
            'the first day of the warning' => ['2026-01-31', 30, 'warning', 30],
            'due today' => ['2026-01-01', 30, 'warning', 0],
            'due yesterday' => ['2025-12-31', 30, 'overdue', -1],
            'no warning wanted: on the day' => ['2026-01-01', 0, 'warning', 0],
            'no warning wanted: the day before' => ['2026-01-02', 0, 'ok', 1],
            'a long warning' => ['2026-03-01', 90, 'warning', 59],
        ];
    }

    /**
     * @dataProvider reminderOdometers
     */
    public function testAReminderByOdometerWarnsFiveHundredKilometresAhead(int $dueOdometer, string $expectedStatus, int $expectedDistance): void
    {
        $bike = $this->bike();          // stands at 9,200 km
        $this->remind($bike, 'Valve check', null, $dueOdometer);

        $item = $this->only($bike);

        self::assertSame($expectedStatus, $item->status);
        self::assertSame('distance', $item->dueBy);
        self::assertSame($expectedDistance, $item->remainingDistance);
        self::assertNull($item->remainingDays);
    }

    public function reminderOdometers(): array
    {
        return [
            'far away' => [12000, 'ok', 2800],
            'just outside the warning' => [9701, 'ok', 501],
            'the edge of the warning' => [9700, 'warning', 500],
            'reached' => [9200, 'warning', 0],
            'passed' => [9199, 'overdue', -1],
        ];
    }

    public function testWithADateAndAnOdometerTheWorseOfTheTwoDecides(): void
    {
        $bike = $this->bike();
        $this->remind($bike, 'Date is worse', '2025-12-01', 20000);
        $this->remind($bike, 'Odometer is worse', '2027-01-01', 9000);
        $this->remind($bike, 'Both fine', '2027-01-01', 20000);
        $this->remind($bike, 'Both overdue', '2025-12-01', 9000);

        $byTitle = [];
        foreach ((new DueList())->forBike($bike, new \DateTimeImmutable(self::TODAY)) as $item) {
            $byTitle[$item->reminder->getTitle()] = [$item->status, $item->dueBy];
        }

        self::assertSame(['overdue', 'time'], $byTitle['Date is worse']);
        self::assertSame(['overdue', 'distance'], $byTitle['Odometer is worse']);
        self::assertSame(['ok', 'time'], $byTitle['Both fine']);
        self::assertSame(['overdue', 'time'], $byTitle['Both overdue'], 'between equals the date is named');
    }

    public function testAFinishedReminderIsNotDue(): void
    {
        $bike = $this->bike();
        $reminder = $this->remind($bike, 'Sell the old tyres', '2025-12-01');
        $list = new DueList();
        self::assertCount(1, $list->forBike($bike, new \DateTimeImmutable(self::TODAY)));
        self::assertSame('overdue', $list->forReminder($reminder, new \DateTimeImmutable(self::TODAY))->status);

        $done = new ReminderDoneCommand();
        $done->date = new \DateTimeImmutable('2025-12-20');
        $reminder->markDone($done, $this->user());

        self::assertSame([], $list->forBike($bike, new \DateTimeImmutable(self::TODAY)));
        self::assertNull($list->forReminder($reminder, new \DateTimeImmutable(self::TODAY)));
    }

    public function testServiceTasksAndRemindersComeInOneListTheMostUrgentFirst(): void
    {
        $bike = $this->bike();
        // 3,650 km in the 365 days before "today": ten kilometres a day.
        $this->service($bike, '2025-12-30', 12850, []);
        $oil = $this->task('Replace engine oil');
        $chain = $this->task('Lubricate chain');
        $coolant = $this->task('Replace coolant');
        $this->follow($bike, $oil, 6000, null);       // due at 15,200: 2,350 km, about 235 days
        $this->follow($bike, $chain, 3000, null);     // was due at 12,200: 650 km over
        $this->follow($bike, $coolant, null, 12);     // was due on 2026-01-01: today
        $this->remind($bike, 'Registration', '2026-01-20', null, 30);
        $this->remind($bike, 'Insurance', '2026-06-01', null, 30);
        $this->remind($bike, 'Vignette', '2025-12-25', null, 30);

        $items = (new DueList())->forBike($bike, new \DateTimeImmutable(self::TODAY));

        self::assertSame(
            [
                ['service', 'Lubricate chain', 'overdue', -65],
                ['reminder', 'Vignette', 'overdue', -7],
                ['service', 'Replace coolant', 'warning', 0],
                ['reminder', 'Registration', 'warning', 19],
                ['reminder', 'Insurance', 'ok', 151],
                ['service', 'Replace engine oil', 'ok', 235],
            ],
            array_map(static fn (DueItem $item): array => [$item->kind, $item->plainTitle(), $item->status, $item->estimatedDays], $items)
        );

        $list = new DueList();
        self::assertSame(
            ['Lubricate chain', 'Vignette', 'Replace coolant', 'Registration'],
            array_map(static fn (DueItem $item): string => $item->plainTitle(), $list->needingAttention($items))
        );
        self::assertSame(
            ['Insurance', 'Replace engine oil'],
            array_map(static fn (DueItem $item): string => $item->plainTitle(), $list->comingUp($items))
        );
        self::assertSame(['Insurance'], array_map(static fn (DueItem $item): string => $item->plainTitle(), $list->comingUp($items, 1)));

        $oilItem = $items[5];
        self::assertSame($oil, $oilItem->task);
        self::assertSame(15200, $oilItem->dueOdometer);
        self::assertSame(2350, $oilItem->remainingDistance);
        self::assertSame('2026-08-24', $oilItem->estimatedDate(new \DateTimeImmutable(self::TODAY))->format('Y-m-d'));
        self::assertSame(6000, $oilItem->serviceStatus['distance']);
    }

    public function testALongListIsCutButRemindersStayInSight(): void
    {
        $bike = $this->bike();
        foreach (['A', 'B', 'C', 'D'] as $letter) {
            $this->follow($bike, $this->task('Task '.$letter), 100, null);      // due at 9,300 km; the vehicle will stand at 12,000
        }
        $this->service($bike, '2025-12-30', 12000, []);
        $this->remind($bike, 'Registration', '2025-12-31');
        $this->remind($bike, 'Insurance', '2026-01-10');

        $list = new DueList();
        $attention = $list->needingAttention($list->forBike($bike, new \DateTimeImmutable(self::TODAY)));
        $titles = static fn (array $items): array => array_map(static fn (DueItem $item): string => $item->plainTitle(), $items);
        self::assertSame(['Task A', 'Task B', 'Task C', 'Task D', 'Registration', 'Insurance'], $titles($attention));

        // The row of the vehicle: what is most urgent, and never without a reminder that needs attention.
        $row = new VehicleDue($bike, $attention);
        self::assertSame(['Task A', 'Registration'], $titles($row->onPhone()));
        self::assertSame(['Task A', 'Registration', 'Insurance'], $titles($row->inSight()));
        self::assertSame([true, false], [$row->isOnPhone($attention[0]), $row->isOnPhone($attention[1])]);

        // Without reminders the first few tasks fill the row.
        $row = new VehicleDue($bike, array_slice($attention, 0, 4));
        self::assertSame(['Task A'], $titles($row->onPhone()));
        self::assertSame(['Task A', 'Task B', 'Task C'], $titles($row->inSight()));

        // A reminder on top is shown once, and the next one that is pressing beside it.
        $row = new VehicleDue($bike, array_slice($attention, 4));
        self::assertSame(['Registration', 'Insurance'], $titles($row->onPhone()));
        self::assertSame(['Registration', 'Insurance'], $titles($row->inSight()));

        self::assertSame([[], []], [(new VehicleDue($bike, []))->onPhone(), (new VehicleDue($bike, []))->inSight()]);
    }

    public function testAVehicleWithLittleHistoryGetsNoGuessedDate(): void
    {
        $list = new DueList();
        $today = new \DateTimeImmutable(self::TODAY);

        $new = $this->bike('2025-12-20');       // bought twelve days ago
        $this->service($new, '2025-12-30', 9500, []);
        self::assertNull($list->dailyDistance($new, $today));

        $parked = $this->bike('2020-01-01');    // has not moved in the past year
        self::assertNull($list->dailyDistance($parked, $today));

        $ridden = $this->bike('2025-07-05');    // 180 days, 1,800 km
        $this->service($ridden, '2025-12-30', 11000, []);
        self::assertSame(10.0, $list->dailyDistance($ridden, $today));

        // Only what was covered in the past year counts, not the years before.
        $old = $this->bike('2015-01-01');
        $this->service($old, '2024-06-01', 60000, []);
        $this->service($old, '2025-12-30', 63650, []);
        self::assertSame(10.0, $list->dailyDistance($old, $today));

        $this->follow($new, $this->task('Replace engine oil'), 6000, null);
        $item = $list->forBike($new, $today)[0];
        self::assertSame('ok', $item->status);
        self::assertNull($item->estimatedDays);
        self::assertNull($item->estimatedDate($today));
        self::assertSame([], $list->comingUp([$item]), 'what nobody can date is not announced');
    }

    public function testTheListOfAnOwnerCoversEveryVehicle(): void
    {
        $motorcycle = $this->bike('2025-01-01', 'Motorcycle');
        $car = $this->bike('2025-01-01', 'Car');
        $this->remind($motorcycle, 'Registration', '2026-03-01');
        $this->remind($car, 'Insurance', '2025-12-15');
        $this->remind($car, 'Vignette', '2026-01-10');

        $owner = $this->getMockBuilder(User::class)->disableOriginalConstructor()->onlyMethods(['getBikes'])->getMock();
        $owner->method('getBikes')->willReturn(new ArrayCollection([$motorcycle, $car]));

        $items = (new DueList())->forOwner($owner, new \DateTimeImmutable(self::TODAY));

        self::assertSame(
            [['Car', 'Insurance', 'overdue'], ['Car', 'Vignette', 'warning'], ['Motorcycle', 'Registration', 'ok']],
            array_map(static fn (DueItem $item): array => [$item->bike->getName(), $item->plainTitle(), $item->status], $items)
        );
    }

    public function testThePlanIsJudgedOnTheDayThatIsAskedFor(): void
    {
        $bike = $this->bike('2025-01-01');
        $this->follow($bike, $this->task('Replace brake fluid'), null, 24);   // due on 2027-01-01

        $on = static fn (string $day): array => PlanStatusCalculator::statusesFor($bike, new \DateTimeImmutable($day))[0];

        self::assertSame(['ok', 365], [$on('2026-01-01')['status'], $on('2026-01-01')['remainingDays']]);
        self::assertSame(['warning', 30], [$on('2026-12-02')['status'], $on('2026-12-02')['remainingDays']]);
        self::assertSame(['overdue', -1], [$on('2027-01-02')['status'], $on('2027-01-02')['remainingDays']]);
        self::assertSame('ok', PlanStatusCalculator::statusesFor($bike, new \DateTimeImmutable('2026-12-01 23:59'))[0]['status'], 'the time of day does not matter');
    }

    private function only(Bike $bike): DueItem
    {
        $items = (new DueList())->forBike($bike, new \DateTimeImmutable(self::TODAY));
        self::assertCount(1, $items);

        return $items[0];
    }

    private function remind(Bike $bike, string $title, ?string $dueDate, ?int $dueOdometer = null, int $warnDays = 30): Reminder
    {
        $command = new ReminderCommand();
        $command->title = $title;
        $command->dueDate = $dueDate === null ? null : new \DateTimeImmutable($dueDate);
        $command->dueOdometer = $dueOdometer;
        $command->warnDays = $warnDays;

        return $bike->createReminder($command, $this->user());
    }

    private function follow(Bike $bike, Task $task, ?int $distance, ?int $months): void
    {
        $command = new PlanLineCommand();
        $command->task = $task;
        $command->distance = $distance;
        $command->months = $months;
        $bike->createPlanLine($command, $this->user());
    }

    private function task(string $name): Task
    {
        $command = new CreateTaskCommand();
        $command->name = $name;

        return new Task($command, $this->user());
    }

    /**
     * @param list<Task> $tasks
     */
    private function service(Bike $bike, string $date, int $odometer, array $tasks): void
    {
        $workshop = $this->getMockBuilder(Workshop::class)->disableOriginalConstructor()->getMock();

        $command = new CreateMaintenanceCommand();
        $command->bike = $bike;
        $command->workshop = $workshop;
        $command->date = new \DateTimeImmutable($date);
        $command->odometer = $odometer;
        $command->spentTime = 1.0;
        $command->unspecifiedCosts = 0.0;
        $maintenance = $bike->createMaintenance($command, $this->user());

        foreach ($tasks as $task) {
            $entry = new CreateMaintenanceTaskCommand();
            $entry->task = $task;
            $entry->cost = 0;
            $entry->comment = '';
            $maintenance->createMaintenanceTask($entry, $this->user());
        }
    }

    private function bike(string $purchased = '2025-01-01', string $name = 'Test vehicle'): Bike
    {
        $command = new CreateBikeCommand();
        $command->nickname = $name;
        $command->purchasePrice = 9500;
        $command->purchaseOdometer = 9200;
        $command->purchaseDate = new \DateTime($purchased);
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
