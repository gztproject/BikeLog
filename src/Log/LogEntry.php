<?php

namespace App\Log;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Refueling\Refueling;
use App\Entity\Reminder\ReminderEvent;

/**
 * One thing that was written down about a vehicle: a refuelling, a service, or
 * a reminder that was marked done.
 */
final class LogEntry
{
    public readonly Bike $bike;

    public readonly \DateTimeInterface $date;

    /** In euros; null for a refuelling that waits for them. */
    public readonly ?float $cost;

    /** 'refueling', 'maintenance' or 'reminder' */
    public readonly string $kind;

    public function __construct(public readonly Refueling|Maintenance|ReminderEvent $record)
    {
        [$this->kind, $this->bike, $this->cost] = match (true) {
            $record instanceof Refueling => ['refueling', $record->getBike(), $record->getPrice()],
            $record instanceof Maintenance => ['maintenance', $record->getBike(), $record->getTotalCost()],
            $record instanceof ReminderEvent => ['reminder', $record->getReminder()->getBike(), $record->getCost()],
        };
        $this->date = $record->getDate();
    }
}
