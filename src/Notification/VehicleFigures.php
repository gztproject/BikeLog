<?php

namespace App\Notification;

use App\Entity\Bike\Bike;

/**
 * What was recorded for one vehicle, or for all of an owner's vehicles
 * together, in one period.
 */
final class VehicleFigures
{
    /**
     *
     * @param Bike|null $bike null for the figures of all vehicles together
     * @param int $distance km, from the odometer readings entered in the period
     * @param float $fuel litres
     * @param float $fuelCost
     * @param int $refuelings
     * @param float|null $consumption l/100 km; null when no full tank in the period tells it
     * @param float $maintenanceCost
     * @param int $maintenances
     * @param float $otherCost what the reminders marked done in the period cost
     * @param array<string, int> $withoutEuros how many refuellings are not in the fuel cost, by the currency they were paid in
     */
    public function __construct(
        public readonly ?Bike $bike,
        public readonly int $distance,
        public readonly float $fuel,
        public readonly float $fuelCost,
        public readonly int $refuelings,
        public readonly ?float $consumption,
        public readonly float $maintenanceCost,
        public readonly int $maintenances,
        public readonly float $otherCost,
        public readonly array $withoutEuros = [],
    ) {
    }

    public function totalCost(): float
    {
        return $this->fuelCost + $this->maintenanceCost + $this->otherCost;
    }

    /**
     * Whether anything at all was recorded in the period.
     */
    public function hasActivity(): bool
    {
        return $this->distance > 0 || $this->refuelings > 0 || $this->maintenances > 0 || $this->otherCost > 0;
    }

    /**
     *
     * @param VehicleFigures[] $figures
     */
    public static function sum(array $figures): self
    {
        $distance = 0;
        $fuel = $fuelCost = $maintenanceCost = $otherCost = 0.0;
        $refuelings = $maintenances = 0;
        $withoutEuros = [];
        foreach ($figures as $one) {
            $distance += $one->distance;
            $fuel += $one->fuel;
            $fuelCost += $one->fuelCost;
            $refuelings += $one->refuelings;
            $maintenanceCost += $one->maintenanceCost;
            $maintenances += $one->maintenances;
            $otherCost += $one->otherCost;
            foreach ($one->withoutEuros as $currency => $times) {
                $withoutEuros[$currency] = ($withoutEuros[$currency] ?? 0) + $times;
            }
        }

        // No consumption: litres per 100 km of a car and a motorcycle together say nothing.
        return new self(null, $distance, $fuel, $fuelCost, $refuelings, null, $maintenanceCost, $maintenances, $otherCost, $withoutEuros);
    }
}
