<?php

namespace App\Tests\Entity;

use App\Entity\Bike\Bike;
use App\Entity\Bike\CreateBikeCommand;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\MaintenanceTask\CreateMaintenanceTaskCommand;
use App\Entity\Component\Component;
use App\Entity\Component\CreateComponentCommand;
use App\Entity\Manufacturer\Manufacturer;
use App\Entity\Model\CreateModelCommand;
use App\Entity\Model\Model;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\ServicePlan\PlanLine;
use App\Entity\ServicePlan\PlanLineCommand;
use App\Entity\Task\CreateTaskCommand;
use App\Entity\Task\Task;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use PHPUnit\Framework\TestCase;

class BikeStatisticsTest extends TestCase
{
    public function testAverageConsumptionIsLitresOverKilometresOfFullTanks(): void
    {
        $bike = $this->createBike();

        $bike->createRefueling($this->createRefuelingCommand('2026-01-01 08:00:00', 10000, 12.0, 18.0, true, true), $this->createUserMock());
        $bike->createRefueling($this->createRefuelingCommand('2026-01-08 08:00:00', 10200, 10.0, 15.0, true, true), $this->createUserMock());
        $bike->createRefueling($this->createRefuelingCommand('2026-01-09 08:00:00', 10220, 1.5, 2.4, true, true), $this->createUserMock());
        $bike->createRefueling($this->createRefuelingCommand('2026-01-10 08:00:00', 10320, 8.0, 12.0, false, true), $this->createUserMock());

        $stats = $bike->getRefuelingStatistics();

        self::assertSame(4.0, $bike->getNumberOfRefuelings());
        // 10 + 1.5 litres over 220 km; the last one was not filled to the top and waits for the next full tank.
        self::assertSame(2, $stats['qualifiedRefuelings']);
        self::assertSame(5.23, round($stats['averageConsumption'], 2));
        self::assertSame(267.83, round($stats['averageRange'], 2));
        self::assertSame(3.0, $stats['minimumFuelQuantity']);
    }

    public function testServiceAlertsUsePurchaseBaselineWhenTaskWasNeverRecorded(): void
    {
        $task = $this->createTask('Replace brake fluid');
        $bike = $this->createBike(new \DateTime('2025-01-01'));
        $this->addOwnLine($bike, $task, null, 6);

        $alerts = $bike->getServiceAlerts();

        self::assertCount(1, $alerts);
        self::assertSame('overdue', $alerts[0]['status']);
        self::assertSame('time', $alerts[0]['dueBy']);
        self::assertTrue($alerts[0]['usesPurchaseBaseline']);
        self::assertFalse($alerts[0]['hasRecordedService']);
        self::assertSame('2025-07-01', $alerts[0]['dueDate']->format('Y-m-d'));
        self::assertNull($alerts[0]['remainingDistance']);
        self::assertSame(
            (new \DateTimeImmutable('today'))->diff($alerts[0]['dueDate'])->format('%r%a'),
            (string) $alerts[0]['remainingDays']
        );
    }

    /**
     * @dataProvider dueSoonWindows
     */
    public function testDueSoonWindowNeverSwallowsAShortInterval(?int $distance, ?int $months, string $windowKey, int $expectedWindow): void
    {
        $bike = $this->createBike(new \DateTime('2025-01-01'));
        $this->addOwnLine($bike, $this->createTask('Task'), $distance, $months);

        $status = $bike->getServiceStatuses()[0];

        self::assertSame($expectedWindow, $status[$windowKey]);
    }

    /**
     * @return array<string, array{?int, ?int, string, int}>
     */
    public function dueSoonWindows(): array
    {
        return [
            'chain lube every 300 km' => [300, null, 'warningDistance', 30],
            'every 4,000 km' => [4000, null, 'warningDistance', 400],
            'every 6,000 km is capped at 500 km' => [6000, null, 'warningDistance', 500],
            'every month' => [null, 1, 'warningDays', 3],
            'every 3 months' => [null, 3, 'warningDays', 9],
            'every 6 months is capped at two weeks' => [null, 6, 'warningDays', 14],
            'every year gets a month' => [null, 12, 'warningDays', 30],
            'every two years gets a month' => [null, 24, 'warningDays', 30],
        ];
    }

    public function testShortDistanceIntervalIsNotDueRightAfterItsService(): void
    {
        $chainLube = $this->createTask('Lubricate chain');
        $inspection = $this->createTask('General inspection');
        $bike = $this->createBike();
        $this->addOwnLine($bike, $chainLube, 300, null);

        $this->addMaintenance($bike, '2025-03-01', 10000, [[$chainLube, 0.0]]);
        self::assertSame('ok', $bike->getServiceStatuses()[0]['status'], '300 km left');
        self::assertSame([], $bike->getServiceAlerts());

        $this->addMaintenance($bike, '2025-03-10', 10269, [[$inspection, 0.0]]);
        self::assertSame('ok', $bike->getServiceStatuses()[0]['status'], '31 km left');

        $this->addMaintenance($bike, '2025-03-11', 10270, [[$inspection, 0.0]]);
        self::assertSame('warning', $bike->getServiceStatuses()[0]['status'], '30 km left');

        $this->addMaintenance($bike, '2025-03-12', 10301, [[$inspection, 0.0]]);
        self::assertSame('overdue', $bike->getServiceStatuses()[0]['status'], '1 km over');
    }

    public function testTaskWithKilometresAndMonthsIsDueAtWhicheverComesFirst(): void
    {
        $oil = $this->createTask('Replace engine oil');
        $other = $this->createTask('General inspection');
        $lastYear = new \DateTimeImmutable('today -13 months');
        $bike = $this->createBike(new \DateTime('2020-01-01'));
        $this->addOwnLine($bike, $oil, 6000, 12);

        // Changed 13 months ago and ridden 1,000 km since: far from 6,000 km,
        // but the year is over.
        $this->addMaintenance($bike, $lastYear->format('Y-m-d'), 20000, [[$oil, 50.0]]);
        $this->addMaintenance($bike, (new \DateTimeImmutable('today -1 day'))->format('Y-m-d'), 21000, [[$other, 0.0]]);

        $status = $bike->getServiceStatuses()[0];
        self::assertSame('overdue', $status['status']);
        self::assertSame('time', $status['dueBy']);
        self::assertSame(5000, $status['remainingDistance']);
        self::assertSame(26000, $status['dueOdometer']);
        self::assertLessThan(0, $status['remainingDays']);
        self::assertSame($lastYear->modify('+12 months')->format('Y-m-d'), $status['dueDate']->format('Y-m-d'));
        self::assertTrue($status['hasRecordedService']);
        self::assertFalse($status['usesPurchaseBaseline']);

        // Changed today: both clocks start again.
        $this->addMaintenance($bike, (new \DateTimeImmutable('today'))->format('Y-m-d'), 21000, [[$oil, 50.0]]);
        $status = $bike->getServiceStatuses()[0];
        self::assertSame('ok', $status['status']);
        self::assertSame(6000, $status['remainingDistance']);
        self::assertSame([], $bike->getServiceAlerts());

        // 5,900 km later, still well inside the year: now the distance is first.
        $this->addMaintenance($bike, (new \DateTimeImmutable('today'))->format('Y-m-d'), 26900, [[$other, 0.0]]);
        $status = $bike->getServiceStatuses()[0];
        self::assertSame('warning', $status['status']);
        self::assertSame('distance', $status['dueBy']);
        self::assertSame(100, $status['remainingDistance']);
    }

    public function testVehicleFollowsTheModelPlanWithItsOwnChanges(): void
    {
        $oil = $this->createTask('Replace engine oil');
        $chain = $this->createTask('Lubricate chain');
        $valves = $this->createTask('Check valve clearance');
        $tires = $this->createTask('Check tire pressure');

        $model = $this->createModel();
        $model->createPlanLine($this->lineCommand($oil, 6000, 12), $this->createUserMock());
        $model->createPlanLine($this->lineCommand($chain, 800, null), $this->createUserMock());
        $model->createPlanLine($this->lineCommand($valves, 24000, null, 'Shim under bucket'), $this->createUserMock());

        $bike = $this->createBike(null, $model);
        self::assertSame(
            ['Replace engine oil' => [6000, 12, 'model'], 'Lubricate chain' => [800, null, 'model'], 'Check valve clearance' => [24000, null, 'model']],
            $this->planOf($bike)
        );

        // Shorter oil interval for this one, no chain on it, and one extra task.
        $this->addOwnLine($bike, $oil, 4000, 12);
        $switchedOff = $this->lineCommand($chain, null, null);
        $switchedOff->enabled = false;
        $bike->createPlanLine($switchedOff, $this->createUserMock());
        $this->addOwnLine($bike, $tires, null, 1);

        self::assertSame(
            ['Replace engine oil' => [4000, 12, 'bike'], 'Check valve clearance' => [24000, null, 'model'], 'Check tire pressure' => [null, 1, 'bike']],
            $this->planOf($bike)
        );
        self::assertCount(3, $bike->getTrackedPlanLines());

        $plan = [];
        foreach ($bike->getServicePlan() as $entry) {
            $plan[$entry['task']->getName()] = $entry;
        }
        self::assertCount(4, $plan, 'the switched-off task is still listed, so it can be switched on again');
        self::assertFalse($plan['Lubricate chain']['enabled']);
        self::assertSame(800, $plan['Lubricate chain']['modelLine']->getDistance());
        self::assertSame(6000, $plan['Replace engine oil']['modelLine']->getDistance());
        self::assertNull($plan['Check tire pressure']['modelLine']);
        self::assertSame('Shim under bucket', $bike->getServiceStatuses()[1]['notes']);

        // The model's own plan is untouched, and another vehicle of the model sees it whole.
        self::assertCount(3, $model->getPlanLines());
        self::assertCount(3, $this->createBike(null, $model)->getServiceStatuses());

        // Taking the vehicle's own line away brings the model's line back.
        $bike->removePlanLine($bike->getOwnPlanLineFor($oil));
        $bike->removePlanLine($bike->getOwnPlanLineFor($chain));
        self::assertSame([6000, 12, 'model'], $this->planOf($bike)['Replace engine oil']);
        self::assertSame([800, null, 'model'], $this->planOf($bike)['Lubricate chain']);
    }

    public function testATaskCanBeInAPlanOnlyOnce(): void
    {
        $oil = $this->createTask('Replace engine oil');
        $model = $this->createModel();
        $model->createPlanLine($this->lineCommand($oil, 6000, null), $this->createUserMock());
        $bike = $this->createBike(null, $model);
        $this->addOwnLine($bike, $oil, 5000, null);

        try {
            $model->createPlanLine($this->lineCommand($oil, 8000, null), $this->createUserMock());
            self::fail('The model accepted the same task twice.');
        } catch (\Exception $e) {
            self::assertCount(1, $model->getPlanLines());
        }

        try {
            $this->addOwnLine($bike, $oil, 3000, null);
            self::fail('The vehicle accepted a second line of its own for the same task.');
        } catch (\Exception $e) {
            self::assertCount(1, $bike->getPlanLines());
        }
    }

    public function testPlanLineNeedsAnIntervalAndOnlyAVehicleCanSwitchOneOff(): void
    {
        $task = $this->createTask('Replace engine oil');
        $model = $this->createModel();

        foreach ([[null, null], [0, 0], ['', '']] as [$distance, $months]) {
            try {
                new PlanLine($this->lineCommand($task, $distance, $months), $model, $this->createUserMock());
                self::fail('A line without an interval was accepted.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('distance', $e->getMessage());
            }
        }

        try {
            new PlanLine($this->lineCommand($task, -5, null), $model, $this->createUserMock());
            self::fail('A negative interval was accepted.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('negative', $e->getMessage());
        }

        $off = $this->lineCommand($task, 6000, null);
        $off->enabled = false;
        try {
            new PlanLine($off, $model, $this->createUserMock());
            self::fail("A model's line was switched off.");
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('switched off', $e->getMessage());
        }

        $line = new PlanLine($this->lineCommand($task, '6000', '', '  10W-40  '), $model, $this->createUserMock());
        self::assertSame(6000, $line->getDistance());
        self::assertNull($line->getMonths());
        self::assertSame('10W-40', $line->getNotes());
        self::assertTrue($line->isTracked());

        $line->update($this->lineCommand($task, null, 12), $this->createUserMock());
        self::assertNull($line->getDistance());
        self::assertSame(12, $line->getMonths());
        self::assertSame('', $line->getNotes());
    }

    public function testVehicleWithoutAModelIsAFuelLogWithNoPlan(): void
    {
        $car = $this->createVehicleWithoutModel('Family car', Bike::KIND_CAR);

        self::assertNull($car->getModel());
        self::assertNull($car->getManufacturerName());
        self::assertSame('Family car', $car->getName());
        self::assertSame(Bike::KIND_CAR, $car->getKind());
        self::assertSame('img/No_motorcycle.png', $car->getPictureFilename());
        self::assertSame([], $car->getServicePlan());
        self::assertSame([], $car->getServiceStatuses());
        self::assertSame([], $car->getServiceAlerts());
        self::assertSame([], $car->getUpcomingServiceEvents());
        self::assertSame([], $car->getComponentStatistics());

        $car->createRefueling($this->createRefuelingCommand('2026-01-01 08:00:00', 150000, 40.0, 60.0, true, true), $this->createUserMock());
        $car->createRefueling($this->createRefuelingCommand('2026-01-15 08:00:00', 150800, 44.0, 66.0, true, true), $this->createUserMock());
        self::assertSame(5.5, $car->getRefuelingStatistics()['averageConsumption']);

        // It can still follow tasks of its own.
        $this->addOwnLine($car, $this->createTask('Replace engine oil'), 15000, 12);
        self::assertCount(1, $car->getServiceStatuses());
        self::assertSame('bike', $car->getServiceStatuses()[0]['source']);
    }

    public function testVehicleNeedsAModelOrANameAndAKnownKind(): void
    {
        $command = $this->bikeCommand(null);
        $command->nickname = '  ';
        try {
            new Bike($command, $this->createUserMock());
            self::fail('A vehicle with neither a model nor a name was accepted.');
        } catch (\Exception $e) {
            self::assertStringContainsString('needs a name', $e->getMessage());
        }

        $command = $this->bikeCommand($this->createModel());
        $command->kind = 'boat';
        try {
            new Bike($command, $this->createUserMock());
            self::fail('An unknown kind of vehicle was accepted.');
        } catch (\Exception $e) {
            self::assertStringContainsString('boat', $e->getMessage());
        }

        $command = $this->bikeCommand($this->createModel());
        $command->nickname = '';
        self::assertSame(Bike::KIND_MOTORCYCLE, (new Bike($command, $this->createUserMock()))->getKind());
    }

    public function testVehicleKeepsItsNameWhenItsModelIsTakenAway(): void
    {
        $command = $this->bikeCommand($this->createModel());
        $command->nickname = '';
        $bike = new Bike($command, $this->createUserMock());
        $nameFromModel = $bike->getName();
        self::assertStringContainsString('Test', $nameFromModel);
        self::assertSame('Maker', $bike->getManufacturerName());

        $bike->changeVehicle(Bike::KIND_CAR, null, $this->createUserMock());

        self::assertNull($bike->getModel());
        self::assertSame(Bike::KIND_CAR, $bike->getKind());
        self::assertSame($nameFromModel, $bike->getName());
        self::assertSame($nameFromModel, $bike->getNickname());

        $other = $this->createModel();
        $bike->changeVehicle(Bike::KIND_MOTORCYCLE, $other, $this->createUserMock());
        self::assertSame($other, $bike->getModel());

        $this->expectException(\InvalidArgumentException::class);
        $bike->changeVehicle('boat', $other, $this->createUserMock());
    }

    public function testDecimalTankSizeIsKeptAndAnEmptyOneFallsBackToTheModel(): void
    {
        $bike = $this->createBike();
        $tankSize = new \ReflectionProperty(Bike::class, 'fuelTankSize');
        $tankSize->setAccessible(true);

        // Decimal columns are hydrated as strings.
        $tankSize->setValue($bike, '12.50');
        self::assertSame(12.5, $bike->getFuelTankSize());

        $tankSize->setValue($bike, '0.00');
        self::assertSame(14.0, $bike->getFuelTankSize());

        $tankSize->setValue($bike, null);
        self::assertSame(14.0, $bike->getFuelTankSize());

        $car = $this->createVehicleWithoutModel('Family car');
        $tankSize->setValue($car, null);
        self::assertSame(0.0, $car->getFuelTankSize());
        $tankSize->setValue($car, '60.00');
        self::assertSame(60.0, $car->getFuelTankSize());
    }

    public function testComponentStatisticsGroupServiceHistoryAndPerformanceAgainstThePlan(): void
    {
        $bike = $this->createBike(new \DateTime('2025-01-01'));
        $oilSystem = $this->createComponent('Oil system', ['sl' => 'Oljni sistem']);
        $chainDrive = $this->createComponent('Chain drive');
        $oilTask = $this->createTask('Oil change', $oilSystem);
        $chainTask = $this->createTask('Chain adjustment', $chainDrive);
        $washTask = $this->createTask('Wash');

        $this->addOwnLine($bike, $oilTask, 5000, null);
        $this->addOwnLine($bike, $chainTask, 1000, null);

        $this->addMaintenance($bike, '2025-03-01', 14000, [[$chainTask, 15.0]]);
        $this->addMaintenance($bike, '2025-06-01', 15000, [[$oilTask, 75.0], [$washTask, 5.0]]);
        $this->addMaintenance($bike, '2025-04-01', 14700, [[$chainTask, 15.0]]);
        $this->addMaintenance($bike, '2025-05-01', 15400, [[$chainTask, 15.0]]);
        $this->addMaintenance($bike, '2025-11-01', 19800, [[$oilTask, 82.0]]);

        $statistics = $bike->getComponentStatistics();
        self::assertCount(2, $statistics, 'a task that belongs to no part is not a part');
        $oilStatistics = $this->findComponentStatistics($statistics, 'Oil system');
        $chainStatistics = $this->findComponentStatistics($statistics, 'Chain drive');

        self::assertSame($oilSystem, $oilStatistics['component']);
        self::assertSame('Oljni sistem', $oilStatistics['component']->getLocalizedName('sl'));
        self::assertSame(1, $oilStatistics['trackedTaskCount']);
        self::assertSame(2, $oilStatistics['servicesRecorded']);
        self::assertSame(4800.0, $oilStatistics['averageDistanceBetweenServices']);
        self::assertSame('on_target', $oilStatistics['taskStats'][0]['performanceKey']);
        self::assertSame(5000, $oilStatistics['taskStats'][0]['planLine']->getDistance());
        self::assertSame(19800, $oilStatistics['lastServiceOdometer']);
        self::assertSame([$oilTask], $oilStatistics['serviceHistory'][1]['tasks']);
        self::assertSame(75.0, (float) $oilStatistics['serviceHistory'][1]['taskCost'], 'the wash is not an oil-system cost');

        self::assertSame(1, $chainStatistics['trackedTaskCount']);
        self::assertSame(3, $chainStatistics['servicesRecorded']);
        self::assertSame(700.0, $chainStatistics['averageDistanceBetweenServices']);
        self::assertSame(1, $chainStatistics['underperformerCount']);
        self::assertSame('underperforming', $chainStatistics['taskStats'][0]['performanceKey']);
        self::assertSame('warning', $chainStatistics['status']);
        self::assertSame('overdue', $chainStatistics['taskStats'][0]['serviceStatus']['status']);
    }

    public function testATaskDoneOnTimeByTheCalendarIsNotCountedAsDoneTooEarly(): void
    {
        $oilSystem = $this->createComponent('Engine oil');
        $oilTask = $this->createTask('Replace engine oil', $oilSystem);
        $bike = $this->createBike(new \DateTime('2022-01-01'));
        $this->addOwnLine($bike, $oilTask, 6000, 12);

        // Once a year, 2,000 km a year: a third of the distance, the whole of the time.
        $this->addMaintenance($bike, '2023-04-01', 12000, [[$oilTask, 50.0]]);
        $this->addMaintenance($bike, '2024-04-01', 14000, [[$oilTask, 50.0]]);
        $this->addMaintenance($bike, '2025-04-01', 16000, [[$oilTask, 50.0]]);

        $taskStatistics = $this->findComponentStatistics($bike->getComponentStatistics(), 'Engine oil')['taskStats'][0];

        self::assertSame('on_target', $taskStatistics['performanceKey']);
        self::assertSame('days', $taskStatistics['actualIntervalUnit']);
        self::assertEqualsWithDelta(1.0, $taskStatistics['performanceRatio'], 0.01);
    }

    public function testNamesFallBackToTheDefaultWhenALanguageHasNoTranslation(): void
    {
        $component = $this->createComponent('  Steering   stem ', ['sl' => ' Ležaji krmila ', 'de' => '  ']);
        $task = $this->createTask('Repack steering stem', $component);

        self::assertSame('Steering stem', $component->getName());
        self::assertSame(['sl' => 'Ležaji krmila'], $component->getTranslations());
        self::assertSame('Ležaji krmila', $component->getLocalizedName('sl'));
        self::assertSame('Ležaji krmila', $component->getLocalizedName('sl_SI'));
        self::assertSame('Steering stem', $component->getLocalizedName('de'));
        self::assertSame('Steering stem', $component->getLocalizedName(null));
        self::assertSame('Repack steering stem', $task->getLocalizedName('sl'));
        self::assertSame($component, $task->getComponent());
        self::assertSame('', $task->getDescription(), 'a description that only repeats the name is not kept');

        $this->expectException(\Exception::class);
        $this->createComponent('   ');
    }

    private function createBike(?\DateTimeInterface $purchaseDate = null, ?Model $model = null): Bike
    {
        $command = $this->bikeCommand($model ?? $this->createModel());
        $command->purchaseDate = $purchaseDate ?? new \DateTime('2025-01-01');

        return new Bike($command, $this->createUserMock());
    }

    private function createVehicleWithoutModel(string $name, string $kind = Bike::KIND_MOTORCYCLE): Bike
    {
        $command = $this->bikeCommand(null);
        $command->nickname = $name;
        $command->kind = $kind;
        $command->fuelTanksize = null;

        return new Bike($command, $this->createUserMock());
    }

    private function bikeCommand(?Model $model): CreateBikeCommand
    {
        $command = new CreateBikeCommand();
        $command->model = $model;
        $command->nickname = 'Workshop Mule';
        $command->purchasePrice = 9500;
        $command->purchaseOdometer = 9200;
        $command->purchaseDate = new \DateTime('2025-01-01');
        $command->year = 2024;
        $command->vin = 'VIN-123456789';
        $command->fuelTanksize = 14;
        $command->pictureFilename = '';

        return $command;
    }

    private function createRefuelingCommand(
        string $datetime,
        int $odometer,
        float $fuelQuantity,
        float $price,
        bool $isTankFull,
        bool $isNotBreakingContinuum
    ): CreateRefuelingCommand {
        $command = new CreateRefuelingCommand();
        $command->datetime = new \DateTimeImmutable($datetime);
        $command->odometer = $odometer;
        $command->fuelQuantity = $fuelQuantity;
        $command->price = $price;
        $command->isTankFull = $isTankFull;
        $command->isNotBreakingContinuum = $isNotBreakingContinuum;
        $command->comment = '';
        $command->latitude = null;
        $command->longitude = null;

        return $command;
    }

    private function lineCommand(Task $task, $distance, $months, ?string $notes = null): PlanLineCommand
    {
        $command = new PlanLineCommand();
        $command->task = $task;
        $command->distance = $distance;
        $command->months = $months;
        $command->notes = $notes;

        return $command;
    }

    private function addOwnLine(Bike $bike, Task $task, ?int $distance, ?int $months): PlanLine
    {
        return $bike->createPlanLine($this->lineCommand($task, $distance, $months), $this->createUserMock());
    }

    /**
     * @return array<string, array{?int, ?int, string}> the followed tasks: name => [km, months, source]
     */
    private function planOf(Bike $bike): array
    {
        $plan = [];
        foreach ($bike->getServiceStatuses() as $status) {
            $plan[$status['task']->getName()] = [$status['distance'], $status['months'], $status['source']];
        }

        return $plan;
    }

    private function createTask(string $name, ?Component $component = null): Task
    {
        $command = new CreateTaskCommand();
        $command->name = $name;
        $command->description = $name;
        $command->component = $component;
        $command->comment = '';

        return new Task($command, $this->createUserMock());
    }

    private function createComponent(string $name, array $translations = []): Component
    {
        $command = new CreateComponentCommand();
        $command->name = $name;
        $command->translations = $translations;

        return new Component($command, $this->createUserMock());
    }

    private function addMaintenance(Bike $bike, string $date, int $odometer, array $tasks): void
    {
        $command = new CreateMaintenanceCommand();
        $command->bike = $bike;
        $command->workshop = $this->createWorkshopMock();
        $command->date = new \DateTimeImmutable($date);
        $command->odometer = $odometer;
        $command->spentTime = 1.0;
        $command->unspecifiedCosts = 0.0;

        $maintenance = $bike->createMaintenance($command, $this->createUserMock());

        foreach ($tasks as [$task, $cost]) {
            $taskCommand = new CreateMaintenanceTaskCommand();
            $taskCommand->task = $task;
            $taskCommand->cost = $cost;
            $taskCommand->comment = '';

            $maintenance->createMaintenanceTask($taskCommand, $this->createUserMock());
        }
    }

    private function findComponentStatistics(array $statistics, string $componentName): array
    {
        foreach ($statistics as $statistic) {
            if ($statistic['name'] === $componentName) {
                return $statistic;
            }
        }

        self::fail(sprintf('Unable to find the statistics of "%s".', $componentName));
    }

    private function createModel(): Model
    {
        $manufacturer = $this->getMockBuilder(Manufacturer::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getName'])
            ->getMock();
        $manufacturer->method('getName')->willReturn('Maker');

        $command = new CreateModelCommand();
        $command->name = 'Test';
        $command->alterName = 'Bike';
        $command->displacement = 600;
        $command->yearFrom = 2020;
        $command->yearTo = 2026;
        $command->vinRanges = [];
        $command->fuelTankSize = 14;
        $command->pictureFilename = '';

        return new Model($command, $manufacturer, $this->createUserMock());
    }

    private function createUserMock(): User
    {
        return $this->getMockBuilder(User::class)
            ->disableOriginalConstructor()
            ->getMock();
    }

    private function createWorkshopMock(): Workshop
    {
        $workshop = $this->getMockBuilder(Workshop::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getName'])
            ->getMock();

        $workshop->method('getName')->willReturn('Workshop');

        return $workshop;
    }
}
