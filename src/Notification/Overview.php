<?php

namespace App\Notification;

use DateTimeImmutable;

/**
 * One owner's month or year in figures.
 */
final class Overview
{
    /**
     *
     * @param DateTimeImmutable $from the first day of the period
     * @param DateTimeImmutable $until the day after its last day
     * @param VehicleFigures[] $vehicles only the vehicles something was recorded for
     * @param VehicleFigures $total
     * @param VehicleFigures $previousTotal the same for the period before, to compare with
     */
    public function __construct(
        public readonly DateTimeImmutable $from,
        public readonly DateTimeImmutable $until,
        public readonly array $vehicles,
        public readonly VehicleFigures $total,
        public readonly VehicleFigures $previousTotal,
    ) {
    }

    public function hasActivity(): bool
    {
        return $this->total->hasActivity();
    }

    public function lastDay(): DateTimeImmutable
    {
        return $this->until->modify('-1 day');
    }
}
