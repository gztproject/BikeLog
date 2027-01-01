<?php
namespace App\Due;

use App\Entity\Bike\Bike;
use App\Entity\Reminder\Reminder;
use App\Entity\User\User;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Everything that is due, in one list: the followed tasks of the service plans
 * and the reminders, the most urgent first.
 *
 * The home page, the vehicle page and the emails read the same list.
 */
class DueList
{
    /** The usage of at most this many past days says how fast a vehicle covers distance. */
    private const USAGE_WINDOW_DAYS = 365;

    /** With less history than this there is no telling. */
    private const USAGE_MINIMUM_DAYS = 30;

    /**
     * Every followed item of one vehicle.
     *
     * @param Bike $bike
     * @param DateTimeInterface|null $today the day to judge from; today when left out
     * @return DueItem[]
     */
    public function forBike(Bike $bike, ?DateTimeInterface $today = null): array
    {
        return $this->sort($this->collect($bike, self::day($today)));
    }

    /**
     * What the service plan of one vehicle asks for, without the reminders:
     * those are about its owner, the plan is for whoever works on it.
     *
     * @return list<DueItem>
     */
    public function servicesFor(Bike $bike, ?DateTimeInterface $today = null): array
    {
        return array_values(array_filter($this->forBike($bike, $today), static fn (DueItem $item): bool => $item->isService()));
    }

    /**
     * Every followed item on every vehicle of one owner.
     *
     * @param User $owner
     * @param DateTimeInterface|null $today
     * @return DueItem[]
     */
    public function forOwner(User $owner, ?DateTimeInterface $today = null): array
    {
        $day = self::day($today);
        $items = [];
        foreach ($owner->getBikes() as $bike) {
            $items = array_merge($items, $this->collect($bike, $day));
        }

        return $this->sort($items);
    }

    /**
     * What is due on each vehicle of one owner, the vehicle that needs
     * something soonest first and the ones without anything to follow last.
     *
     * @param User $owner
     * @param DateTimeInterface|null $today
     * @return VehicleDue[]
     */
    public function byVehicle(User $owner, ?DateTimeInterface $today = null): array
    {
        $day = self::day($today);
        $vehicles = [];
        foreach ($owner->getBikes() as $bike) {
            $vehicles[] = new VehicleDue($bike, $this->sort($this->collect($bike, $day)));
        }

        usort($vehicles, static function (VehicleDue $left, VehicleDue $right): int {
            if ($left->items === [] || $right->items === []) {
                return [$left->items === [], $left->bike->getName()] <=> [$right->items === [], $right->bike->getName()];
            }

            return self::compare($left->items[0], $right->items[0]);
        });

        return $vehicles;
    }

    /**
     * The items that are overdue or due soon.
     *
     * @param DueItem[] $items
     * @return DueItem[]
     */
    public function needingAttention(array $items): array
    {
        return array_values(array_filter($items, static fn (DueItem $item): bool => $item->needsAttention()));
    }

    /**
     * The next items that are not due yet, as far as it can be told when they
     * will be.
     *
     * @param DueItem[] $items
     * @param int $limit
     * @return DueItem[]
     */
    public function comingUp(array $items, int $limit = 5): array
    {
        $later = array_filter($items, static fn (DueItem $item): bool => ! $item->needsAttention() && $item->estimatedDays !== null);

        return array_slice(array_values($later), 0, $limit);
    }

    /**
     * Where one reminder stands. Null for a finished one.
     *
     * @param Reminder $reminder
     * @param DateTimeInterface|null $today
     * @return DueItem|null
     */
    public function forReminder(Reminder $reminder, ?DateTimeInterface $today = null): ?DueItem
    {
        $day = self::day($today);

        return $this->reminderItem($reminder, $day, $this->dailyDistance($reminder->getBike(), $day));
    }

    /**
     * How many kilometres a day the vehicle has covered lately, judged from
     * its odometer entries of the past year. Null when there is too little
     * history or it has not moved.
     *
     * @param Bike $bike
     * @param DateTimeImmutable $today
     * @return float|null
     */
    public function dailyDistance(Bike $bike, DateTimeImmutable $today): ?float
    {
        $purchased = new DateTimeImmutable($bike->getPurchaseDate()->format('Y-m-d'));
        $windowStart = $today->modify(sprintf('-%d days', self::USAGE_WINDOW_DAYS));
        $start = $purchased > $windowStart ? $purchased : $windowStart;

        $days = (int) $start->diff($today)->format('%r%a');
        if ($days < self::USAGE_MINIMUM_DAYS) {
            return null;
        }

        $distance = $bike->getOdometer() - $bike->getHighestOdometerUntil($start);

        return $distance > 0 ? $distance / $days : null;
    }

    /**
     *
     * @return DueItem[]
     */
    private function collect(Bike $bike, DateTimeImmutable $today): array
    {
        $dailyDistance = $this->dailyDistance($bike, $today);
        $items = [];

        foreach (PlanStatusCalculator::statusesFor($bike, $today) as $status) {
            $items[] = new DueItem(
                DueItem::KIND_SERVICE,
                $bike,
                $status['status'],
                $status['dueBy'],
                $status['dueDate'],
                $status['remainingDays'],
                $status['dueOdometer'],
                $status['remainingDistance'],
                self::estimateDays($status['remainingDays'], $status['remainingDistance'], $dailyDistance),
                $status['task'],
                null,
                $status
            );
        }

        foreach ($bike->getReminders() as $reminder) {
            $item = $this->reminderItem($reminder, $today, $dailyDistance);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private function reminderItem(Reminder $reminder, DateTimeImmutable $today, ?float $dailyDistance): ?DueItem
    {
        if (! $reminder->isActive()) {
            return null;
        }

        $statuses = [];
        $remainingDays = null;
        $remainingDistance = null;

        if ($reminder->getDueDate() !== null) {
            $remainingDays = (int) $today->diff($reminder->getDueDate())->format('%r%a');
            $statuses['time'] = PlanStatusCalculator::judge($remainingDays, $reminder->getWarnDays());
        }

        if ($reminder->getDueOdometer() !== null) {
            $remainingDistance = $reminder->getDueOdometer() - $reminder->getBike()->getOdometer();
            $statuses['distance'] = PlanStatusCalculator::judge($remainingDistance, PlanStatusCalculator::WARNING_MAX_DISTANCE);
        }

        // Whichever is in the worse state decides; between equals, the date.
        $dueBy = null;
        foreach ($statuses as $unit => $status) {
            if ($dueBy === null || PlanStatusCalculator::rank($status) < PlanStatusCalculator::rank($statuses[$dueBy])) {
                $dueBy = $unit;
            }
        }

        return new DueItem(
            DueItem::KIND_REMINDER,
            $reminder->getBike(),
            $statuses[$dueBy],
            $dueBy,
            $reminder->getDueDate(),
            $remainingDays,
            $reminder->getDueOdometer(),
            $remainingDistance,
            self::estimateDays($remainingDays, $remainingDistance, $dailyDistance),
            null,
            $reminder
        );
    }

    /**
     * In how many days something is expected to be due: by its date, or by
     * its distance at the rate the vehicle is used, whichever is sooner.
     */
    private static function estimateDays(?int $remainingDays, ?int $remainingDistance, ?float $dailyDistance): ?int
    {
        $estimates = [];
        if ($remainingDays !== null) {
            $estimates[] = $remainingDays;
        }
        if ($remainingDistance !== null && $dailyDistance !== null) {
            $estimates[] = (int) round($remainingDistance / $dailyDistance);
        }

        return $estimates === [] ? null : min($estimates);
    }

    /**
     * Overdue first, then due soon, then the rest; within each, the one
     * expected soonest, and the ones nobody can date last.
     *
     * @param DueItem[] $items
     * @return DueItem[]
     */
    private function sort(array $items): array
    {
        usort($items, [self::class, 'compare']);

        return $items;
    }

    private static function compare(DueItem $left, DueItem $right): int
    {
        return [PlanStatusCalculator::rank($left->status), $left->estimatedDays ?? PHP_INT_MAX, $left->plainTitle(), $left->bike->getName()]
            <=> [PlanStatusCalculator::rank($right->status), $right->estimatedDays ?? PHP_INT_MAX, $right->plainTitle(), $right->bike->getName()];
    }

    private static function day(?DateTimeInterface $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date === null ? 'today' : $date->format('Y-m-d'));
    }
}
