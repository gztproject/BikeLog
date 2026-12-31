<?php
namespace App\Entity\Reminder;

/**
 * What a reminder says: used both to create one and to change it.
 */
class ReminderCommand
{
    /** @var \App\Entity\Bike\Bike|null */
    public $bike;

    /** @var string|null */
    public $title;

    /** @var \DateTimeInterface|null */
    public $dueDate;

    /** @var int|null */
    public $dueOdometer;

    /** @var int|null every this many… */
    public $repeatEvery;

    /** @var string …months or years */
    public $repeatUnit = Reminder::UNIT_YEARS;

    /** @var int */
    public $warnDays = Reminder::DEFAULT_WARN_DAYS;

    /** @var string|null */
    public $notes;

    public static function fromReminder(Reminder $reminder): self
    {
        $command = new self();
        $command->bike = $reminder->getBike();
        $command->title = $reminder->getTitle();
        $command->dueDate = $reminder->getDueDate();
        $command->dueOdometer = $reminder->getDueOdometer();
        $command->warnDays = $reminder->getWarnDays();
        $command->notes = $reminder->getNotes();

        $months = $reminder->getRepeatMonths();
        if ($months !== null && $months % 12 === 0) {
            $command->repeatEvery = intdiv($months, 12);
            $command->repeatUnit = Reminder::UNIT_YEARS;
        } elseif ($months !== null) {
            $command->repeatEvery = $months;
            $command->repeatUnit = Reminder::UNIT_MONTHS;
        }

        return $command;
    }

    /**
     * The repeat in months, or null when the reminder does not repeat.
     */
    public function repeatMonths(): ?int
    {
        if ($this->repeatEvery === null || (int) $this->repeatEvery <= 0) {
            return null;
        }

        return (int) $this->repeatEvery * ($this->repeatUnit === Reminder::UNIT_YEARS ? 12 : 1);
    }
}
