<?php
namespace App\Entity\Reminder;

/**
 * "This is done": when, what it cost, and when it is due next.
 */
class ReminderDoneCommand
{
    /** @var \DateTimeInterface|null the day it was done */
    public $date;

    /** @var int|null */
    public $odometer;

    /** @var float|string|null */
    public $cost;

    /** @var string|null */
    public $notes;

    /** @var \DateTimeInterface|null left empty together with the odometer: the reminder is finished */
    public $nextDueDate;

    /** @var int|null */
    public $nextDueOdometer;
}
