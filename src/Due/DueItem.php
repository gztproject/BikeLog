<?php
namespace App\Due;

use App\Entity\Bike\Bike;
use App\Entity\Reminder\Reminder;
use App\Entity\Task\Task;
use DateTimeImmutable;

/**
 * One thing that is due on a vehicle, whether it comes from the service plan
 * or from a reminder. Pages and emails show these and nothing else.
 */
final class DueItem
{
    public const KIND_SERVICE = 'service';

    public const KIND_REMINDER = 'reminder';

    /**
     *
     * @param string $kind KIND_SERVICE or KIND_REMINDER
     * @param Bike $bike
     * @param string $status 'overdue', 'warning' (due soon) or 'ok'
     * @param string|null $dueBy 'distance' or 'time': which of the two decides the status
     * @param DateTimeImmutable|null $dueDate
     * @param int|null $remainingDays negative when overdue
     * @param int|null $dueOdometer
     * @param int|null $remainingDistance negative when overdue
     * @param int|null $estimatedDays in how many days it is expected to be due, with distance turned into
     *        days at the rate the vehicle is used; null when that cannot be told
     * @param Task|null $task for a service item
     * @param Reminder|null $reminder for a reminder
     * @param array|null $serviceStatus the full status of a service item, as PlanStatusCalculator gives it
     */
    public function __construct(
        public readonly string $kind,
        public readonly Bike $bike,
        public readonly string $status,
        public readonly ?string $dueBy,
        public readonly ?DateTimeImmutable $dueDate,
        public readonly ?int $remainingDays,
        public readonly ?int $dueOdometer,
        public readonly ?int $remainingDistance,
        public readonly ?int $estimatedDays,
        public readonly ?Task $task = null,
        public readonly ?Reminder $reminder = null,
        public readonly ?array $serviceStatus = null,
    ) {
    }

    public function isService(): bool
    {
        return $this->kind === self::KIND_SERVICE;
    }

    public function isReminder(): bool
    {
        return $this->kind === self::KIND_REMINDER;
    }

    /**
     * Overdue or due soon.
     */
    public function needsAttention(): bool
    {
        return $this->status !== PlanStatusCalculator::STATUS_OK;
    }

    /**
     * The day it is expected to be due, when only a distance says so.
     */
    public function estimatedDate(DateTimeImmutable $today): ?DateTimeImmutable
    {
        return $this->estimatedDays === null ? null : $today->modify(sprintf('%+d days', $this->estimatedDays));
    }

    /**
     * The name to show when no translation is involved (logs, plain text).
     */
    public function plainTitle(): string
    {
        return $this->isReminder() ? $this->reminder->getTitle() : $this->task->getName();
    }
}
