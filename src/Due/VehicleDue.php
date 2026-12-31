<?php
namespace App\Due;

use App\Entity\Bike\Bike;

/**
 * What is due on one vehicle, for a page that has one row for each: a few
 * items are shown there, the rest is counted.
 */
final class VehicleDue
{
    /** How many items a row shows where there is room. */
    private const WIDE = 3;

    /**
     *
     * @param Bike $bike
     * @param DueItem[] $items everything that is followed, the most urgent first
     */
    public function __construct(
        public readonly Bike $bike,
        public readonly array $items,
    ) {
    }

    /**
     * What a phone shows: the most urgent item. A reminder that needs
     * attention is shown as well: a date somebody else has set, such as
     * registration or insurance, must not hide behind a service task that has
     * been overdue for a year.
     *
     * @return DueItem[]
     */
    public function onPhone(): array
    {
        return array_values(array_filter([$this->items[0] ?? null, $this->pressingReminders()[0] ?? null]));
    }

    /**
     * What a wider screen shows: the first few items and every reminder that
     * needs attention.
     *
     * @return DueItem[]
     */
    public function inSight(): array
    {
        $chosen = [...array_slice($this->items, 0, 1), ...$this->pressingReminders()];
        foreach ($this->items as $item) {
            if (count($chosen) >= self::WIDE) {
                break;
            }
            if (! in_array($item, $chosen, true)) {
                $chosen[] = $item;
            }
        }

        return array_values(array_filter($this->items, static fn (DueItem $item): bool => in_array($item, $chosen, true)));
    }

    public function isOnPhone(DueItem $item): bool
    {
        return in_array($item, $this->onPhone(), true);
    }

    /**
     *
     * @return DueItem[] reminders that are overdue or due soon, without the very first item
     */
    private function pressingReminders(): array
    {
        return array_values(array_filter(
            array_slice($this->items, 1),
            static fn (DueItem $item): bool => $item->isReminder() && $item->needsAttention()
        ));
    }
}
