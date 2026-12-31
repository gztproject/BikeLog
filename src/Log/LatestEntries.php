<?php

namespace App\Log;

use App\Entity\User\User;

/**
 * What was written down last, on all vehicles of an owner together.
 */
final class LatestEntries
{
    /**
     * @return LogEntry[] the latest day first; within a day, what was entered last
     */
    public function of(User $owner, int $limit): array
    {
        $records = [];
        foreach ($owner->getBikes() as $bike) {
            array_push($records, ...$bike->getRefuelings(), ...$bike->getMaintenances());
            foreach ($bike->getReminders() as $reminder) {
                array_push($records, ...$reminder->getEvents());
            }
        }

        usort($records, static fn (object $a, object $b): int => [$b->getDate()->format('Y-m-d'), $b->getCreatedOn()] <=> [$a->getDate()->format('Y-m-d'), $a->getCreatedOn()]);

        return array_map(static fn (object $record): LogEntry => new LogEntry($record), array_slice($records, 0, $limit));
    }
}
