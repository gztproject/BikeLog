<?php

namespace App\Tests\Entity;

use App\Entity\Refueling\CreateRefuelingCommand;
use PHPUnit\Framework\TestCase;

/**
 * What one vehicle gets when somebody filled before it from the same pump.
 * The form shows it while it is typed in: tests/js/refueling/figures.test.cjs
 * holds the script against the same examples.
 */
final class PumpShareTest extends TestCase
{
    /**
     * @dataProvider examples
     */
    public function testEachGetsWhatWentIntoTheirVehicle(array $example): void
    {
        $command = $this->command($example['litres'], $example['paid'], $example['before']);

        self::assertEqualsWithDelta($example['own']['litres'], $command->getOwnFuelQuantity(), 0.000001);
        self::assertEqualsWithDelta($example['own']['paid'], $command->getOwnPrice(), 0.000001);
    }

    public function examples(): iterable
    {
        foreach (json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/pump-share.json'), true, 512, JSON_THROW_ON_ERROR) as $example) {
            yield $example['name'] => [$example];
        }
    }

    public function testWithoutAnybodyBeforeItIsLeftAsItWasEntered(): void
    {
        $command = $this->command('12.345', '18.231', null);

        self::assertSame('12.345', $command->getOwnFuelQuantity());
        self::assertSame('18.231', $command->getOwnPrice());
    }

    private function command(mixed $litres, mixed $paid, ?float $before): CreateRefuelingCommand
    {
        $command = new CreateRefuelingCommand();
        $command->fuelQuantity = $litres;
        $command->price = $paid;
        $command->pumpStart = $before;

        return $command;
    }
}
