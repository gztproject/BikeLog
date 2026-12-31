<?php

namespace App\Tests\Entity;

use App\Entity\Bike\Bike;
use App\Entity\Bike\CreateBikeCommand;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Refueling\Refueling;
use App\Entity\User\User;
use PHPUnit\Framework\TestCase;

/**
 * Consumption is measured from one full tank to the next.
 */
final class ConsumptionTest extends TestCase
{
    private const FULL = true;
    private const PARTIAL = false;
    private const AFTER_A_GAP = false;

    private Bike $bike;
    private int $day = 0;

    protected function setUp(): void
    {
        $command = new CreateBikeCommand();
        $command->nickname = 'Berlingo';
        $command->kind = Bike::KIND_CAR;
        $command->purchasePrice = 9000;
        $command->purchaseOdometer = 9000;
        $command->purchaseDate = new \DateTime('2025-01-01');
        $command->year = 2020;
        $command->vin = '';
        $command->fuelTanksize = 50;
        $command->pictureFilename = '';

        $this->bike = new Bike($command, $this->createStub(User::class));
    }

    public function testAPartialRefuellingCountsWithTheNextFullTank(): void
    {
        $first = $this->refuel(10000, 40, self::FULL);
        $partial = $this->refuel(10100, 8, self::PARTIAL);
        $full = $this->refuel(10400, 12, self::FULL);
        $next = $this->refuel(10600, 14, self::FULL);

        self::assertNull($first->getConsumption(), 'Nobody knows what was used before the first full tank.');
        self::assertNull($partial->getConsumption());
        self::assertNull($partial->getRange());
        self::assertSame(100, $partial->getDistance(), 'It still says how far it was since the last stop.');

        // 8 + 12 litres since 10,000 km.
        self::assertSame(20.0, $full->getMeasuredFuel());
        self::assertSame(400, $full->getMeasuredDistance());
        self::assertSame(5.0, $full->getConsumption());
        self::assertSame(1000.0, $full->getRange());

        // The partial one is not counted again.
        self::assertSame(14.0, $next->getMeasuredFuel());
        self::assertSame(200, $next->getMeasuredDistance());
        self::assertEqualsWithDelta(7.0, $next->getConsumption(), 0.0001);

        $this->assertAverage(34 / 600 * 100, 2);
    }

    public function testSeveralPartialRefuellingsInARowAllCount(): void
    {
        $this->refuel(10000, 40, self::FULL);
        $this->refuel(10100, 5, self::PARTIAL);
        $this->refuel(10250, 6, self::PARTIAL);
        $this->refuel(10300, 7, self::PARTIAL);
        $full = $this->refuel(10500, 12, self::FULL);

        self::assertSame(30.0, $full->getMeasuredFuel());
        self::assertSame(500, $full->getMeasuredDistance());
        $this->assertAverage(6.0, 1);
    }

    public function testMeasuringStartsWithTheFirstFullTank(): void
    {
        $this->refuel(10000, 10, self::PARTIAL);
        $firstFull = $this->refuel(10200, 30, self::FULL);
        self::assertNull($firstFull->getConsumption(), 'How much was in the tank at 10,000 km is not known.');
        $this->assertAverage(0.0, 0);

        $second = $this->refuel(10500, 18, self::FULL);
        self::assertEqualsWithDelta(6.0, $second->getConsumption(), 0.0001);
        $this->assertAverage(6.0, 1);
    }

    public function testNothingIsMeasuredAcrossARefuellingThatWasNotRecorded(): void
    {
        $this->refuel(10000, 40, self::FULL);
        $this->refuel(10200, 5, self::PARTIAL);
        $afterGap = $this->refuel(10900, 20, self::FULL, self::AFTER_A_GAP);
        $next = $this->refuel(11100, 13, self::FULL);

        self::assertNull($afterGap->getConsumption());
        self::assertSame(200, $next->getMeasuredDistance());
        self::assertEqualsWithDelta(6.5, $next->getConsumption(), 0.0001);
        $this->assertAverage(6.5, 1);
    }

    public function testAPartialRefuellingAfterAGapMeasuresNothingAndNorDoesTheFullOneAfterIt(): void
    {
        $this->refuel(10000, 40, self::FULL);
        $partial = $this->refuel(10900, 20, self::PARTIAL, self::AFTER_A_GAP);
        $full = $this->refuel(11100, 13, self::FULL);

        self::assertNull($partial->getConsumption());
        self::assertNull($full->getConsumption(), '13 litres over 200 km would leave out what was in the tank.');
        $this->assertAverage(0.0, 0);
    }

    public function testToppingUpAtTheSameReadingCounts(): void
    {
        $this->refuel(10000, 40, self::FULL);
        $this->refuel(10200, 10, self::PARTIAL);
        $full = $this->refuel(10200, 4, self::FULL);

        self::assertSame(0, $full->getDistance());
        self::assertEqualsWithDelta(7.0, $full->getConsumption(), 0.0001);
    }

    public function testTwoFullTanksAtTheSameReadingMeasureNothing(): void
    {
        $this->refuel(10000, 40, self::FULL);
        $again = $this->refuel(10000, 1, self::FULL);

        self::assertNull($again->getConsumption());
        self::assertNull($again->getRange());
        $this->assertAverage(0.0, 0);
    }

    public function testALongTripWeighsMoreThanAShortOneInTheAverage(): void
    {
        $this->refuel(10000, 40, self::FULL);
        $city = $this->refuel(10100, 8, self::FULL);
        $motorway = $this->refuel(11000, 36, self::FULL);

        self::assertSame(8.0, $city->getConsumption());
        self::assertSame(4.0, $motorway->getConsumption());
        // 44 litres over 1,000 km, not halfway between 8 and 4.
        $this->assertAverage(4.4, 2);
        self::assertEqualsWithDelta(50 / 4.4 * 100, $this->bike->getAverageRange(), 0.01);
    }

    public function testAFewLitresCountTowardsTheAverageButAreNotComparedWithIt(): void
    {
        $this->refuel(10000, 40, self::FULL);
        $topUp = $this->refuel(10010, 2, self::FULL);
        $this->refuel(10110, 8, self::PARTIAL);
        $little = $this->refuel(10120, 2, self::FULL);
        $least = $this->bike->getRefuelingStatistics()['minimumFuelQuantity'];

        self::assertSame(9.0, $least);
        self::assertSame(20.0, $topUp->getConsumption());
        self::assertFalse($topUp->isStatisticallyRelevant($least));
        self::assertTrue($little->isStatisticallyRelevant($least), 'It stands on 10 litres, not on the last 2.');
        self::assertFalse($this->bike->getRefuelings()[2]->isStatisticallyRelevant(), 'A partial one is never compared.');
        $this->assertAverage(12 / 120 * 100, 2);
    }

    private function refuel(int $odometer, float $litres, bool $full, bool $followsOn = true): Refueling
    {
        $command = new CreateRefuelingCommand();
        $command->datetime = (new \DateTimeImmutable('2026-01-01'))->modify('+'.$this->day++.' days');
        $command->odometer = $odometer;
        $command->fuelQuantity = $litres;
        $command->price = $litres * 1.5;
        $command->isTankFull = $full;
        $command->isNotBreakingContinuum = $followsOn;
        $command->comment = '';

        return $this->bike->createRefueling($command, $this->createStub(User::class));
    }

    private function assertAverage(float $expected, int $tanks): void
    {
        self::assertEqualsWithDelta($expected, $this->bike->getAverageConsumption(), 0.0001);
        self::assertSame($tanks, $this->bike->getQualifiedRefuelings());
    }
}
