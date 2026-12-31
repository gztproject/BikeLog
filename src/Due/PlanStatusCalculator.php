<?php
namespace App\Due;

use App\Entity\Bike\Bike;
use App\Entity\ServicePlan\PlanLine;
use App\Entity\Task\Task;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Works out where each followed task of a vehicle's service plan stands: how
 * far it is from being due by distance, by time, or by both.
 *
 * It only reads the vehicle, so the same answer can be shown on a page, put
 * into the due list or sent in an email.
 */
final class PlanStatusCalculator
{
    public const STATUS_OVERDUE = 'overdue';

    public const STATUS_WARNING = 'warning';

    public const STATUS_OK = 'ok';

    /** A task counts as "due soon" inside the last tenth of its interval… */
    private const WARNING_FRACTION = 0.1;

    /** …but no earlier than this before the due point. */
    public const WARNING_MAX_DISTANCE = 500;

    private const WARNING_MAX_DAYS = 14;

    private const WARNING_MAX_DAYS_YEARLY = 30;

    private const RANK = [self::STATUS_OVERDUE => 0, self::STATUS_WARNING => 1, self::STATUS_OK => 2];

    /**
     * One entry per followed task, in the order of the plan.
     *
     * @param Bike $bike
     * @param DateTimeInterface|null $today the day to judge from; today when left out
     * @return array[]
     */
    public static function statusesFor(Bike $bike, ?DateTimeInterface $today = null): array
    {
        $referenceDate = self::day($today);
        $statuses = [];

        foreach ($bike->getServicePlan() as $entry) {
            if (! $entry['line']->isTracked()) {
                continue;
            }

            $statuses[] = self::statusOf($bike, $entry['line'], $entry['source'], $referenceDate);
        }

        return $statuses;
    }

    /**
     * The same entries, the most urgent first.
     *
     * @param array[] $statuses
     * @return array[]
     */
    public static function sortByUrgency(array $statuses): array
    {
        usort($statuses, [self::class, 'compare']);

        return $statuses;
    }

    public static function rank(string $status): int
    {
        return self::RANK[$status] ?? 99;
    }

    /**
     * 'overdue' below zero, 'warning' inside the warning window, else 'ok'.
     */
    public static function judge(int $remaining, int $warningThreshold): string
    {
        if ($remaining < 0) {
            return self::STATUS_OVERDUE;
        }

        return $remaining <= $warningThreshold ? self::STATUS_WARNING : self::STATUS_OK;
    }

    /**
     * Where one plan line stands, and which of distance and time is closer.
     *
     * @param Bike $bike
     * @param PlanLine $planLine
     * @param string $source 'model' or 'bike'
     * @param DateTimeImmutable $referenceDate
     * @return array
     */
    private static function statusOf(Bike $bike, PlanLine $planLine, string $source, DateTimeImmutable $referenceDate): array
    {
        $task = $planLine->getTask();
        $distance = $planLine->getDistance();
        $months = $planLine->getMonths();
        $lastServiceDate = self::lastDone($bike, $task);
        $lastServiceOdometer = $bike->getLastTaskOdometer($task);

        $status = [
            'task' => $task,
            'planLine' => $planLine,
            'source' => $source,
            'distance' => $distance,
            'months' => $months,
            'notes' => $planLine->getNotes(),
            'status' => self::STATUS_OK,
            'dueBy' => null,
            'remainingDistance' => null,
            'remainingDays' => null,
            'warningDistance' => null,
            'warningDays' => null,
            'dueOdometer' => null,
            'dueDate' => null,
            'lastServiceDate' => $lastServiceDate,
            'lastServiceOdometer' => $lastServiceOdometer > 0 ? $lastServiceOdometer : null,
            'hasRecordedService' => $lastServiceDate !== null || $lastServiceOdometer > 0,
            'usesPurchaseBaseline' => false,
            // How much of the interval is used up, from 0 to 1, by the unit that comes first.
            'used' => 0.0,
            'sortValue' => PHP_FLOAT_MAX,
        ];

        // How much of the interval is left, per unit; the smaller one is the
        // one that comes first.
        $remainingFractions = [];
        $statuses = [];

        if ($distance !== null) {
            $baselineOdometer = $lastServiceOdometer > 0 ? $lastServiceOdometer : $bike->getPurchaseOdometer();
            $status['usesPurchaseBaseline'] = $status['usesPurchaseBaseline'] || $lastServiceOdometer === 0;
            $status['warningDistance'] = self::distanceWarning($distance);
            $status['dueOdometer'] = $baselineOdometer + $distance;
            $status['remainingDistance'] = $status['dueOdometer'] - $bike->getOdometer();

            $statuses['distance'] = self::judge($status['remainingDistance'], $status['warningDistance']);
            $remainingFractions['distance'] = $status['remainingDistance'] / $distance;
        }

        if ($months !== null) {
            $baselineDate = DateTimeImmutable::createFromInterface($lastServiceDate ?? $bike->getPurchaseDate())->setTime(0, 0);
            $dueDate = $baselineDate->add(new DateInterval('P' . $months . 'M'));
            $intervalDays = max(1, (int) $baselineDate->diff($dueDate)->format('%a'));

            $status['usesPurchaseBaseline'] = $status['usesPurchaseBaseline'] || $lastServiceDate === null;
            $status['warningDays'] = self::timeWarning($months, $intervalDays);
            $status['dueDate'] = $dueDate;
            $status['remainingDays'] = (int) $referenceDate->diff($dueDate)->format('%r%a');

            $statuses['time'] = self::judge($status['remainingDays'], $status['warningDays']);
            $remainingFractions['time'] = $status['remainingDays'] / $intervalDays;
        }

        // The unit to show first is the one in the worst state, and between
        // equals the one with the least of its interval left.
        $dueBy = null;
        foreach ($statuses as $unit => $unitStatus) {
            if ($dueBy === null
                || self::RANK[$unitStatus] < self::RANK[$statuses[$dueBy]]
                || (self::RANK[$unitStatus] === self::RANK[$statuses[$dueBy]] && $remainingFractions[$unit] < $remainingFractions[$dueBy])) {
                $dueBy = $unit;
            }
        }

        if ($dueBy !== null) {
            $status['dueBy'] = $dueBy;
            $status['status'] = $statuses[$dueBy];
            $status['sortValue'] = $remainingFractions[$dueBy];
            $status['used'] = max(0.0, min(1.0, 1 - $remainingFractions[$dueBy]));
        }

        return $status;
    }

    private static function lastDone(Bike $bike, Task $task): ?DateTimeInterface
    {
        $timestamp = $bike->getLastTaskDate($task);

        return $timestamp <= 0 ? null : (new DateTimeImmutable())->setTimestamp($timestamp);
    }

    /**
     * How many kilometres before the due point a task counts as "due soon".
     *
     * Short intervals get a proportional window: with a fixed 500 km window a
     * task that repeats every 300 km would never be "ok".
     */
    private static function distanceWarning(int $distance): int
    {
        return min(self::WARNING_MAX_DISTANCE, max(1, (int) round($distance * self::WARNING_FRACTION)));
    }

    /**
     * How many days before the due date a task counts as "due soon": a tenth
     * of the interval, but at most two weeks, or a month for yearly tasks.
     */
    private static function timeWarning(int $months, int $intervalDays): int
    {
        $longest = $months >= 12 ? self::WARNING_MAX_DAYS_YEARLY : self::WARNING_MAX_DAYS;

        return min($longest, max(1, (int) round($intervalDays * self::WARNING_FRACTION)));
    }

    private static function compare(array $left, array $right): int
    {
        return [self::rank($left['status']), $left['sortValue'], $left['task']->getName()]
            <=> [self::rank($right['status']), $right['sortValue'], $right['task']->getName()];
    }

    private static function day(?DateTimeInterface $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date === null ? 'today' : $date->format('Y-m-d'));
    }
}
