<?php

namespace App\Log;

use App\Entity\Bike\Bike;
use App\Entity\Task\Task;

/**
 * When a task was last done on a vehicle, and how far apart the times were.
 *
 * A tyre is changed when it is worn and not when a plan says so. How long the
 * ones before it lasted is the best there is to go by for the next one.
 */
final class TaskHistory
{
    /**
     * @param int        $times           on how many services it was done
     * @param float|null $averageDistance in kilometres; null when it was done only once
     * @param int|null   $averageDays     null when it was done only once
     */
    private function __construct(
        public readonly Task $task,
        public readonly int $times,
        public readonly \DateTimeImmutable $lastDate,
        public readonly int $lastOdometer,
        public readonly ?float $averageDistance,
        public readonly ?int $averageDays,
    ) {
    }

    /**
     * Of every task that was ever done on the vehicle, the one that is done most first. Jobs in words of their own
     * are not among them: nobody can tell whether two of them are the same.
     *
     * @return array<string, self> by the id of the task
     */
    public static function allOf(Bike $bike): array
    {
        $tasks = [];
        $times = [];
        foreach ($bike->getMaintenances() as $service) {
            foreach ($service->getMaintenanceTasks() as $done) {
                if ($done->getTask() === null) {
                    continue;
                }
                $taskId = $done->getTask()->getId()->toString();
                $tasks[$taskId] = $done->getTask();
                // The same task twice on one service, both forks for example, is done once.
                $times[$taskId][$service->getId()->toString()] = [$service->getDate()->format('Y-m-d'), $service->getOdometer()];
            }
        }

        $histories = [];
        foreach ($times as $taskId => $services) {
            $histories[$taskId] = self::from($tasks[$taskId], array_values($services));
        }
        uasort($histories, static fn (self $a, self $b): int => [$b->times, $b->lastDate, $a->task->getName()] <=> [$a->times, $a->lastDate, $b->task->getName()]);

        return $histories;
    }

    /**
     * The average as somebody would say it, for a plan: 13,090 km is every 13,000 km.
     */
    public function suggestedDistance(): ?int
    {
        if ($this->averageDistance === null) {
            return null;
        }
        $step = match (true) {
            $this->averageDistance >= 10000 => 1000,
            $this->averageDistance >= 1000 => 500,
            default => 100,
        };
        $distance = (int) round($this->averageDistance / $step) * $step;

        return $distance > 0 ? $distance : null;
    }

    /**
     * @param non-empty-list<array{string, int}> $services the day and the odometer reading of each
     */
    private static function from(Task $task, array $services): self
    {
        sort($services);
        $times = count($services);
        $distance = 0;
        foreach ($services as $place => [, $odometer]) {
            $distance += $place === 0 ? 0 : max(0, $odometer - $services[$place - 1][1]);
        }
        $first = new \DateTimeImmutable($services[0][0]);
        $last = new \DateTimeImmutable($services[$times - 1][0]);

        return new self(
            $task,
            $times,
            $last,
            $services[$times - 1][1],
            $times < 2 ? null : $distance / ($times - 1),
            $times < 2 ? null : (int) round((int) $first->diff($last)->format('%a') / ($times - 1)),
        );
    }
}
