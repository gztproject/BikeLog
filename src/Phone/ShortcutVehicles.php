<?php

namespace App\Phone;

use App\Entity\Bike\Bike;
use App\Entity\User\User;
use App\Repository\Refueling\RefuelingRepository;

/**
 * The vehicles of a rider in the order their refuelling shortcuts are listed
 * on a phone.
 *
 * The order stays the same from day to day, oldest vehicle first: a shortcut
 * that was dragged onto the home screen must not turn into another vehicle
 * after the next refuelling. Android shows the first three only, so with more
 * vehicles the three that were refuelled most often in the past year come first.
 */
final class ShortcutVehicles
{
    /** How many shortcuts Chrome on Android lists under the icon of an app. */
    public const SHOWN_ON_ANDROID = 3;

    public function __construct(private readonly RefuelingRepository $refuelings)
    {
    }

    /**
     * @return list<Bike>
     */
    public function of(User $user): array
    {
        $bikes = array_values($user->getBikes()->toArray());
        usort($bikes, self::olderFirst(...));
        if (count($bikes) <= self::SHOWN_ON_ANDROID) {
            return $bikes;
        }

        $times = $this->refuelings->countByVehicleSince($user, new \DateTimeImmutable('today -1 year'));
        $byUse = $bikes;
        // Sorting is stable: of two vehicles refuelled equally often the older one stays ahead.
        usort($byUse, static fn (Bike $a, Bike $b): int => ($times[(string) $b->getId()] ?? 0) <=> ($times[(string) $a->getId()] ?? 0));
        $shown = array_slice($byUse, 0, self::SHOWN_ON_ANDROID);

        return [
            ...array_filter($bikes, static fn (Bike $bike): bool => in_array($bike, $shown, true)),
            ...array_filter($bikes, static fn (Bike $bike): bool => ! in_array($bike, $shown, true)),
        ];
    }

    private static function olderFirst(Bike $a, Bike $b): int
    {
        return [$a->getCreatedOn(), (string) $a->getId()] <=> [$b->getCreatedOn(), (string) $b->getId()];
    }
}
