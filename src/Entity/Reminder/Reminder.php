<?php
namespace App\Entity\Reminder;

use App\Entity\Base\AggregateBase;
use App\Entity\Bike\Bike;
use App\Entity\User\User;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Something to remember for one vehicle that is not part of its service plan:
 * registration, the technical inspection, insurance, a vignette.
 *
 * It is due on a date, at an odometer reading, or at whichever of the two
 * comes first, and may come back every N months. Marking it done records what
 * it cost and moves it to the next date; one that does not repeat is finished.
 *
 * @ORM\Entity(repositoryClass="App\Repository\Reminder\ReminderRepository")
 * @ORM\Table(name="reminder")
 */
class Reminder extends AggregateBase
{
    public const UNIT_MONTHS = 'months';

    public const UNIT_YEARS = 'years';

    public const DEFAULT_WARN_DAYS = 30;

    public const MAX_WARN_DAYS = 365;

    public const MAX_REPEAT_MONTHS = 600;

    public const MAX_ODOMETER = 9999999;

    public const MAX_NOTES = 1024;

    /**
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Bike\Bike", inversedBy="reminders")
     * @ORM\JoinColumn(nullable=false)
     */
    private $bike;

    /**
     *
     * @ORM\Column(type="string", length=255)
     */
    private $title;

    /**
     *
     * @ORM\Column(type="date_immutable", nullable=true)
     */
    private $dueDate;

    /**
     *
     * @ORM\Column(type="integer", nullable=true)
     */
    private $dueOdometer;

    /**
     * Comes back every this many months after it was due.
     *
     * @ORM\Column(type="integer", nullable=true)
     */
    private $repeatMonths;

    /**
     * How many days before the due date it starts to count as "due soon".
     *
     * @ORM\Column(type="integer", options={"default": 30})
     */
    private $warnDays;

    /**
     *
     * @ORM\Column(type="string", length=1024, nullable=true)
     */
    private $notes;

    /**
     * Set when a reminder was done and is not due again.
     *
     * @ORM\Column(type="date_immutable", nullable=true)
     */
    private $completedOn;

    /**
     *
     * @ORM\OneToMany(targetEntity="App\Entity\Reminder\ReminderEvent", mappedBy="reminder", cascade={"persist", "remove"}, orphanRemoval=true)
     * @ORM\OrderBy({"date" = "DESC"})
     */
    private $events;

    /**
     *
     * @param ReminderCommand $c
     * @param Bike $bike
     * @param User $user
     */
    public function __construct(ReminderCommand $c, Bike $bike, User $user)
    {
        parent::__construct($user);
        $this->bike = $bike;
        $this->events = new ArrayCollection();
        $this->apply($c);
    }

    /**
     * Changes what the reminder says. One that was finished is due again.
     *
     * @param ReminderCommand $c
     * @param User $user
     * @return Reminder
     */
    public function update(ReminderCommand $c, User $user): Reminder
    {
        $this->apply($c);
        $this->completedOn = null;
        parent::updateBase($user);

        return $this;
    }

    /**
     * Records that it was done. With a next date or odometer it is due again
     * then; without either it is finished.
     *
     * @param ReminderDoneCommand $c
     * @param User $user
     * @return ReminderEvent
     */
    public function markDone(ReminderDoneCommand $c, User $user): ReminderEvent
    {
        $event = new ReminderEvent($c, $this, $user);

        $nextDate = self::day($c->nextDueDate);
        $nextOdometer = self::wholeNumberOrNull($c->nextDueOdometer, 'The next odometer reading');

        $this->events->add($event);

        if ($nextDate === null && $nextOdometer === null) {
            $this->completedOn = $event->getDate();
        } else {
            $this->dueDate = $nextDate;
            $this->dueOdometer = $nextOdometer;
            $this->completedOn = null;
            if ($nextDate === null) {
                // Without a date there is nothing left to repeat from.
                $this->repeatMonths = null;
            }
        }

        parent::updateBase($user);

        return $event;
    }

    /**
     * When a repeating reminder is due next if it is done on the given day:
     * the due date moved on by whole intervals until it lies after that day,
     * so a yearly registration stays on its day of the year however late or
     * early it was renewed.
     *
     * @param DateTimeInterface $doneOn
     * @return DateTimeImmutable|null null when the reminder does not repeat
     */
    public function suggestNextDueDate(DateTimeInterface $doneOn): ?DateTimeImmutable
    {
        if ($this->repeatMonths === null) {
            return null;
        }

        $done = self::day($doneOn);
        $anchor = $this->dueDate ?? $done;

        for ($steps = 1; $steps <= 1200; $steps++) {
            $next = self::addMonths($anchor, $steps * $this->repeatMonths);
            if ($next > $done) {
                return $next;
            }
        }

        return null;
    }

    public function getBike(): Bike
    {
        return $this->bike;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDueDate(): ?DateTimeImmutable
    {
        return $this->dueDate;
    }

    public function getDueOdometer(): ?int
    {
        return $this->dueOdometer;
    }

    public function getRepeatMonths(): ?int
    {
        return $this->repeatMonths;
    }

    public function getWarnDays(): int
    {
        return $this->warnDays;
    }

    public function getNotes(): string
    {
        return (string) $this->notes;
    }

    public function getCompletedOn(): ?DateTimeImmutable
    {
        return $this->completedOn;
    }

    /**
     * Still waiting to be done, as opposed to finished.
     */
    public function isActive(): bool
    {
        return $this->completedOn === null;
    }

    /**
     * The times it was done, newest first.
     *
     * @return Collection|ReminderEvent[]
     */
    public function getEvents(): Collection
    {
        return $this->events;
    }

    public function getLastEvent(): ?ReminderEvent
    {
        $last = null;
        foreach ($this->events as $event) {
            if ($last === null || $event->getDate() > $last->getDate()) {
                $last = $event;
            }
        }

        return $last;
    }

    public function getTotalCost(): float
    {
        $total = 0.0;
        foreach ($this->events as $event) {
            $total += $event->getCost();
        }

        return round($total, 2);
    }

    public function __toString(): string
    {
        return (string) $this->title;
    }

    private function apply(ReminderCommand $c): void
    {
        $title = trim(preg_replace('/\s+/u', ' ', (string) $c->title));
        if ($title === '') {
            throw new \InvalidArgumentException('A reminder needs a title.');
        }
        if (mb_strlen($title) > 255) {
            throw new \InvalidArgumentException('The title of a reminder is at most 255 characters long.');
        }

        $dueDate = self::day($c->dueDate);
        $dueOdometer = self::wholeNumberOrNull($c->dueOdometer, 'The odometer reading');
        if ($dueDate === null && $dueOdometer === null) {
            throw new \InvalidArgumentException('A reminder needs a due date, an odometer reading, or both.');
        }

        $repeatMonths = $c->repeatMonths();
        if ($repeatMonths !== null && $repeatMonths > self::MAX_REPEAT_MONTHS) {
            throw new \InvalidArgumentException('That is too long between two reminders.');
        }
        if ($repeatMonths !== null && $dueDate === null) {
            throw new \InvalidArgumentException('A reminder that repeats needs a due date to repeat from.');
        }

        $warnDays = $c->warnDays === null || $c->warnDays === '' ? self::DEFAULT_WARN_DAYS : (int) $c->warnDays;
        if ($warnDays < 0 || $warnDays > self::MAX_WARN_DAYS) {
            throw new \InvalidArgumentException('The warning can be between 0 and 365 days before the due date.');
        }

        $notes = trim((string) $c->notes);
        if (mb_strlen($notes) > self::MAX_NOTES) {
            throw new \InvalidArgumentException('The notes of a reminder are at most 1024 characters long.');
        }

        $this->title = $title;
        $this->dueDate = $dueDate;
        $this->dueOdometer = $dueOdometer;
        $this->repeatMonths = $repeatMonths;
        $this->warnDays = $warnDays;
        $this->notes = $notes === '' ? null : $notes;
    }

    /**
     * The calendar day of a moment, without its time.
     */
    public static function day(?DateTimeInterface $date): ?DateTimeImmutable
    {
        return $date === null ? null : new DateTimeImmutable($date->format('Y-m-d'));
    }

    /**
     * The same day of the month some months later; the last day of that month
     * when it has no such day (31 January + 1 month is 28 or 29 February).
     */
    public static function addMonths(DateTimeImmutable $date, int $months): DateTimeImmutable
    {
        $day = (int) $date->format('j');
        $first = $date->modify('first day of this month')->modify(sprintf('%+d months', $months));

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min($day, (int) $first->format('t')));
    }

    /**
     *
     * @param mixed $value
     * @param string $what
     * @return int|null
     */
    private static function wholeNumberOrNull($value, string $what): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new \InvalidArgumentException($what . ' must be a whole number.');
        }
        if ((int) $value < 0 || (int) $value > self::MAX_ODOMETER) {
            throw new \InvalidArgumentException($what . ' is out of range.');
        }

        return (int) $value;
    }
}
