<?php

namespace App\PumpStop;

use App\Entity\PumpStop\PumpTurn;
use App\Entity\Refueling\Refueling;
use App\Entity\User\User;
use App\Repository\PumpStop\PumpStopRepository;

/**
 * Who was at the pump the last time, in the order they were filled: the same
 * ones are likely to be there the next time.
 */
final class LastVehicles
{
    public function __construct(private readonly PumpStopRepository $stops)
    {
    }

    /**
     * @return list<array{vehicle: string|null, name: string}> without a vehicle it is somebody else's. Empty before the first refuelling
     */
    public function of(User $user): array
    {
        $last = self::lastRefuelling($user);
        if ($last === null) {
            return [];
        }
        // Several that were sent from the phone at once were entered in the same second. Their stops know the time.
        $stop = $this->stops->ofRefuelling($last) === null ? null : $this->stops->lastRecordedOf($user);

        $there = [];
        foreach ($stop?->getTurns() ?? [] as $turn) {
            if ($turn->isOwn() ? self::isStillThere($turn, $user) : $there !== [] || ! $turn->isOnlyAReading()) {
                $there[] = ['vehicle' => $turn->isOwn() ? (string) $turn->getBike()->getId() : null, 'name' => $turn->getName()];
            }
        }

        return array_filter(array_column($there, 'vehicle')) === [] ? [['vehicle' => (string) $last->getBike()->getId(), 'name' => '']] : $there;
    }

    private static function isStillThere(PumpTurn $turn, User $user): bool
    {
        return $turn->getRefueling() !== null && $user->getBikes()->contains($turn->getBike());
    }

    private static function lastRefuelling(User $user): ?Refueling
    {
        $last = null;
        foreach ($user->getBikes() as $bike) {
            foreach ($bike->getRefuelings() as $refueling) {
                if ($last === null || [$refueling->getDate(), $refueling->getCreatedOn()] > [$last->getDate(), $last->getCreatedOn()]) {
                    $last = $refueling;
                }
            }
        }

        return $last;
    }
}
