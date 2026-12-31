<?php
namespace App\Entity\Reminder;

use App\Entity\Base\AggregateBase;
use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * One time a reminder was done: the day, what it cost, and a note.
 *
 * @ORM\Entity()
 * @ORM\Table(name="reminder_event")
 */
class ReminderEvent extends AggregateBase
{
    public const MAX_COST = 99999999.99;

    /**
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Reminder\Reminder", inversedBy="events")
     * @ORM\JoinColumn(nullable=false)
     */
    private $reminder;

    /**
     *
     * @ORM\Column(type="date_immutable")
     */
    private $date;

    /**
     *
     * @ORM\Column(type="integer", nullable=true)
     */
    private $odometer;

    /**
     *
     * @ORM\Column(type="decimal", precision=10, scale=2)
     */
    private $cost;

    /**
     *
     * @ORM\Column(type="string", length=1024, nullable=true)
     */
    private $notes;

    /**
     *
     * @param ReminderDoneCommand $c
     * @param Reminder $reminder
     * @param User $user
     */
    public function __construct(ReminderDoneCommand $c, Reminder $reminder, User $user)
    {
        $date = Reminder::day($c->date);
        if ($date === null) {
            throw new \InvalidArgumentException('Say on which day it was done.');
        }

        $cost = $c->cost === null || $c->cost === '' ? 0.0 : $c->cost;
        if (! is_numeric($cost) || (float) $cost < 0 || (float) $cost > self::MAX_COST) {
            throw new \InvalidArgumentException('The cost must be an amount of zero or more.');
        }

        $odometer = $c->odometer === null || $c->odometer === '' ? null : $c->odometer;
        if ($odometer !== null && (! is_numeric($odometer) || (int) $odometer < 0 || (int) $odometer > Reminder::MAX_ODOMETER)) {
            throw new \InvalidArgumentException('The odometer reading is out of range.');
        }

        $notes = trim((string) $c->notes);
        if (mb_strlen($notes) > Reminder::MAX_NOTES) {
            throw new \InvalidArgumentException('The notes are at most 1024 characters long.');
        }

        parent::__construct($user);
        $this->reminder = $reminder;
        $this->date = $date;
        $this->odometer = $odometer === null ? null : (int) $odometer;
        $this->cost = number_format((float) $cost, 2, '.', '');
        $this->notes = $notes === '' ? null : $notes;
    }

    public function getReminder(): Reminder
    {
        return $this->reminder;
    }

    public function getDate(): DateTimeImmutable
    {
        return $this->date;
    }

    public function getOdometer(): ?int
    {
        return $this->odometer;
    }

    public function getCost(): float
    {
        return (float) $this->cost;
    }

    public function getNotes(): string
    {
        return (string) $this->notes;
    }
}
