<?php

namespace App\Refueling;

use App\Bike\VehicleColour;
use App\Entity\Bike\Bike;
use App\Entity\Refueling\Refueling;

/**
 * What the form has to know about a vehicle to work out the tank while it is
 * being typed in: where the last one ended and what is usual for the vehicle.
 *
 * Only a help for the eye. What is saved is worked out by RefuelingChain and
 * Refueling::getConsumption().
 */
final class PumpFigures
{
    /**
     * For a new refuelling. It is measured from the latest one.
     *
     * @return array<string, mixed>
     */
    public static function forNew(Bike $bike): array
    {
        return self::figures($bike, $bike->getLastRefueling(), null) + ['purchase' => $bike->getPurchaseOdometer()];
    }

    /**
     * For a correction. It is measured from the one before it, for as long as
     * it stays on its day: on another day another one can come before it.
     *
     * @return array<string, mixed>
     */
    public static function forCorrection(Refueling $refueling): array
    {
        $bike = $refueling->getBike();
        $ordered = $bike->getRefuelingsInOrder();
        $position = array_search($refueling, $ordered, true);
        $before = $position === false || $position === 0 ? null : $ordered[$position - 1];

        return self::figures($bike, $before, $refueling->getDate());
    }

    /**
     * @return array<string, mixed>
     */
    private static function figures(Bike $bike, ?Refueling $previous, ?\DateTimeInterface $onlyOn): array
    {
        $statistics = $bike->getRefuelingStatistics();

        return [
            'colour' => VehicleColour::of($bike),
            'previous' => $previous === null ? null : [
                'odometer' => $previous->getOdometer(),
                'day' => $previous->getDate()->format('Y-m-d'),
            ],
            'onlyOn' => $onlyOn?->format('Y-m-d'),
            'average' => $statistics['qualifiedRefuelings'] > 0 ? round($statistics['averageConsumption'], 2) : null,
            'leastFuel' => $statistics['minimumFuelQuantity'],
        ];
    }
}
