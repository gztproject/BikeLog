<?php

namespace App\Notification;

use App\Due\DueItem;
use App\Due\DueList;
use App\Entity\Notification\SentNotification;
use App\Entity\User\User;
use App\Repository\Notification\SentNotificationRepository;
use DateTimeImmutable;

/**
 * Which due items a user has not been told about yet.
 *
 * A user is told about an item once when it becomes due soon and once when it
 * becomes overdue. When the item is done its next cycle starts, and with it
 * the next two notices.
 */
class DueNotices
{
    public function __construct(private readonly DueList $dueList, private readonly SentNotificationRepository $sent)
    {
    }

    /**
     *
     * @return array<string, DueItem> the items to tell the user about, most urgent first, keyed by reference
     */
    public function pending(User $user, DateTimeImmutable $today): array
    {
        $told = $this->sent->referencesFor($user, SentNotification::KIND_DUE);

        $pending = [];
        foreach ($this->dueList->needingAttention($this->dueList->forOwner($user, $today)) as $item) {
            $reference = self::reference($item);
            if (! isset($told[$reference])) {
                $pending[$reference] = $item;
            }
        }

        return $pending;
    }

    /**
     * Names an item in one state of one cycle: what it is, when it is due,
     * and whether it is due soon or overdue.
     */
    public static function reference(DueItem $item): string
    {
        $subject = $item->isReminder()
            ? 'r:'.$item->reminder->getId()
            : 's:'.$item->bike->getId().':'.$item->task->getId();

        return sprintf('%s:%s:%s:%s', $subject, $item->dueDate?->format('Ymd') ?? '-', $item->dueOdometer ?? '-', $item->status);
    }
}
