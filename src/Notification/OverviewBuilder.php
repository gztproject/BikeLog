<?php

namespace App\Notification;

use App\Entity\Bike\Bike;
use App\Entity\User\User;
use DateTimeImmutable;

/**
 * Adds up what an owner recorded in a month or a year.
 */
class OverviewBuilder
{
    /**
     * The calendar month that holds the given day.
     */
    public function month(User $owner, DateTimeImmutable $day): Overview
    {
        $from = new DateTimeImmutable($day->format('Y-m-01'));

        return $this->build($owner, $from, $from->modify('+1 month'), $from->modify('-1 month'));
    }

    public function year(User $owner, int $year): Overview
    {
        $from = new DateTimeImmutable(sprintf('%04d-01-01', $year));

        return $this->build($owner, $from, $from->modify('+1 year'), $from->modify('-1 year'));
    }

    /**
     *
     * @param User $owner
     * @param DateTimeImmutable $from the first day
     * @param DateTimeImmutable $until the day after the last day
     * @param DateTimeImmutable $previousFrom the first day of the period before, which ends where this one starts
     */
    public function build(User $owner, DateTimeImmutable $from, DateTimeImmutable $until, DateTimeImmutable $previousFrom): Overview
    {
        $vehicles = [];
        $previous = [];
        foreach ($owner->getBikes() as $bike) {
            $figures = $this->figures($bike, $from, $until);
            if ($figures->hasActivity()) {
                $vehicles[] = $figures;
            }
            $previous[] = $this->figures($bike, $previousFrom, $from);
        }

        usort($vehicles, static fn (VehicleFigures $a, VehicleFigures $b): int => [$b->distance, (string) $a->bike->getName()] <=> [$a->distance, (string) $b->bike->getName()]);

        return new Overview($from, $until, $vehicles, VehicleFigures::sum($vehicles), VehicleFigures::sum($previous));
    }

    public function figures(Bike $bike, DateTimeImmutable $from, DateTimeImmutable $until): VehicleFigures
    {
        $first = $from->format('Y-m-d');
        $end = $until->format('Y-m-d');
        $within = static fn (\DateTimeInterface $date): bool => $date->format('Y-m-d') >= $first && $date->format('Y-m-d') < $end;

        // The odometer is only known where an entry was made, so the distance
        // of a period is what the entries made in it add up to.
        $distance = max(0, $bike->getHighestOdometerUntil($until->modify('-1 day')) - $bike->getHighestOdometerUntil($from->modify('-1 day')));

        $fuel = $fuelCost = 0.0;
        $refuelings = 0;
        $withoutEuros = [];
        $measuredFuel = 0.0;
        $measuredDistance = 0;
        foreach ($bike->getRefuelings() as $refueling) {
            if (! $within($refueling->getDate())) {
                continue;
            }
            $refuelings++;
            $fuel += $refueling->getFuelQuantity();
            $fuelCost += $refueling->getPrice() ?? 0.0;
            if ($refueling->getPrice() === null) {
                $withoutEuros[$refueling->getPaidCurrency()] = ($withoutEuros[$refueling->getPaidCurrency()] ?? 0) + 1;
            }
            // Fuel of a full tank is measured from the previous full one, also when that was before the period.
            $measuredFuel += $refueling->getMeasuredFuel() ?? 0.0;
            $measuredDistance += $refueling->getMeasuredDistance() ?? 0;
        }

        $maintenanceCost = 0.0;
        $maintenances = 0;
        foreach ($bike->getMaintenances() as $maintenance) {
            if ($within($maintenance->getDate())) {
                $maintenances++;
                $maintenanceCost += $maintenance->getTotalCost();
            }
        }

        $otherCost = 0.0;
        foreach ($bike->getReminders() as $reminder) {
            foreach ($reminder->getEvents() as $event) {
                if ($within($event->getDate())) {
                    $otherCost += $event->getCost();
                }
            }
        }

        return new VehicleFigures(
            $bike,
            $distance,
            $fuel,
            $fuelCost,
            $refuelings,
            $measuredDistance > 0 ? $measuredFuel / $measuredDistance * 100 : null,
            $maintenanceCost,
            $maintenances,
            $otherCost,
            $withoutEuros
        );
    }
}
