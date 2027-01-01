<?php

namespace App\Refueling;

use App\Entity\Bike\Bike;
use App\Entity\Refueling\Refueling;

/**
 * What the form has to know about a vehicle to work out the tank while it is
 * being typed in: the refuelling before it, when the tank was last full, what
 * went in since, and what is usual for the vehicle.
 *
 * Only a help for the eye. What is saved is worked out by RefuelingChain and
 * Refueling::getConsumption().
 */
final class PumpFigures
{
    /**
     * For a new refuelling. It is measured from the latest one.
     *
     * @param \DateTimeInterface|null $waitsSince the day of one after it that has no figures yet, or does not fit
     *
     * @return array<string, mixed>
     */
    public static function forNew(Bike $bike, ?\DateTimeInterface $waitsSince = null): array
    {
        return self::figures($bike, $bike->getLastRefueling(), null) + ['purchase' => $bike->getPurchaseOdometer(), 'waits' => $waitsSince?->format('Y-m-d')];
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
            'colour' => $bike->getColour(),
            'previous' => $previous === null ? null : [
                'odometer' => $previous->getOdometer(),
                'day' => $previous->getDate()->format('Y-m-d'),
            ],
            'lastFull' => self::lastFull($previous),
            'onlyOn' => $onlyOn?->format('Y-m-d'),
            'average' => $statistics['qualifiedRefuelings'] > 0 ? round($statistics['averageConsumption'], 2) : null,
            'leastFuel' => $statistics['minimumFuelQuantity'],
        ];
    }

    /**
     * The last time the tank was full, and the litres of the partial
     * refuellings after it: the next full tank is measured from there. Null
     * when that is not known, because the tank was never full or something was
     * not recorded since. Refueling::getConsumption() measures the same way.
     *
     * @return array{odometer: int, litresSince: float}|null
     */
    private static function lastFull(?Refueling $previous): ?array
    {
        $litres = 0.0;
        for ($at = $previous; $at !== null; $at = $at->getPreviousRefueling()) {
            if ($at->isTankFull()) {
                return ['odometer' => $at->getOdometer(), 'litresSince' => round($litres, 2)];
            }
            $litres += $at->getFuelQuantity();
        }

        return null;
    }
}
