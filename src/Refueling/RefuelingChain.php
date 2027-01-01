<?php

namespace App\Refueling;

use App\Entity\Bike\Bike;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Refueling\Refueling;
use App\Entity\Refueling\UpdateRefuelingCommand;
use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps the refuellings of a vehicle chained in the order they happened.
 *
 * Each refuelling points at the one before it. Consumption is measured along
 * these links, from one full tank to the next. A refuelling that does not
 * follow on from the one before ("something was not recorded in between")
 * starts a new chain and points at nothing. When one is added for a past day, corrected
 * or removed, the links around it have to move with it, and the vehicle has
 * to know which one is the latest.
 */
final class RefuelingChain
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Records a refuelling and saves it.
     *
     * @throws \Exception when the vehicle refuses it
     */
    public function add(Bike $bike, CreateRefuelingCommand $command, User $user): Refueling
    {
        $startsNewChain = $this->startsNewChain($bike);
        $refueling = $bike->createRefueling($command, $user);

        if ($bike->getLastRefueling() === $refueling) {
            // The latest one: the vehicle has linked it to the one before.
            $this->entityManager->persist($refueling);
            $this->entityManager->persist($bike);
            $this->entityManager->flush();

            return $refueling;
        }

        // Entered for a day in the past: it goes where it belongs in the chain.
        if (! $command->isNotBreakingContinuum) {
            $startsNewChain->attach($refueling);
        }
        // This is the one that was missing before the next: that one follows on from it now.
        $next = $this->after($bike, $refueling);
        if ($next !== null) {
            $startsNewChain->detach($next);
        }
        $this->relink($bike, $startsNewChain, $user);

        return $refueling;
    }

    /**
     * Records refuellings from a file, for whichever days, and saves them.
     *
     * @param CreateRefuelingCommand[] $commands
     */
    public function addAll(Bike $bike, array $commands, User $user): void
    {
        $startsNewChain = $this->startsNewChain($bike);
        $added = new \SplObjectStorage();
        foreach ($commands as $command) {
            $refueling = $bike->importRefueling($command, $user);
            $added->attach($refueling);
            if (! $command->isNotBreakingContinuum) {
                $startsNewChain->attach($refueling);
            }
        }

        // As in add(): one that was there already follows on from what was missing before it.
        $before = null;
        foreach ($bike->getRefuelingsInOrder() as $refueling) {
            if ($before !== null && $added->contains($before) && ! $added->contains($refueling)) {
                $startsNewChain->detach($refueling);
            }
            $before = $refueling;
        }

        $this->relink($bike, $startsNewChain, $user);
    }

    /**
     * Corrects a refuelling and saves it.
     */
    public function correct(Refueling $refueling, UpdateRefuelingCommand $command, User $user): void
    {
        $bike = $refueling->getBike();
        $startsNewChain = $this->startsNewChain($bike);

        $refueling->update($command, $user);

        if ($command->isNotBreakingContinuum) {
            $startsNewChain->detach($refueling);
        } else {
            $startsNewChain->attach($refueling);
        }
        $this->relink($bike, $startsNewChain, $user);
    }

    /**
     * Deletes a refuelling.
     */
    public function remove(Refueling $refueling, User $user): void
    {
        $bike = $refueling->getBike();
        $startsNewChain = $this->startsNewChain($bike);

        // What was not recorded before this one is still not recorded before the next.
        $next = $this->after($bike, $refueling);
        if ($next !== null && $startsNewChain->contains($refueling)) {
            $startsNewChain->attach($next);
        }
        $startsNewChain->detach($refueling);

        $bike->removeRefueling($refueling);
        $this->relink($bike, $startsNewChain, $user, $refueling);
    }

    /**
     * Whether a refuelling follows on from the one before it. The first one
     * does: there is nothing before it that could be missing.
     */
    public function followsOn(Refueling $refueling): bool
    {
        return ! $this->startsNewChain($refueling->getBike())->contains($refueling);
    }

    /**
     * Which refuellings start a new chain although one comes before them.
     *
     * @return \SplObjectStorage<Refueling, true>
     */
    public function startsNewChain(Bike $bike): \SplObjectStorage
    {
        $starts = new \SplObjectStorage();
        foreach ($bike->getRefuelingsInOrder() as $position => $refueling) {
            if ($position > 0 && $refueling->getPreviousRefueling() === null) {
                $starts->attach($refueling);
            }
        }

        return $starts;
    }

    private function after(Bike $bike, Refueling $refueling): ?Refueling
    {
        $ordered = $bike->getRefuelingsInOrder();
        $position = array_search($refueling, $ordered, true);

        return $position === false ? null : ($ordered[$position + 1] ?? null);
    }

    /**
     * Links every refuelling of the vehicle to the one before it, in the
     * order they happened now, and notes the latest one on the vehicle.
     *
     * @param \SplObjectStorage<Refueling, true> $startsNewChain
     * @param Refueling|null                    $removed        taken off the vehicle, to delete
     */
    private function relink(Bike $bike, \SplObjectStorage $startsNewChain, User $user, ?Refueling $removed = null): void
    {
        $links = [];
        $before = null;
        foreach ($bike->getRefuelingsInOrder() as $refueling) {
            $links[] = [$refueling, $startsNewChain->contains($refueling) ? null : $before];
            $before = $refueling;
        }
        $last = $before;

        $this->entityManager->wrapInTransaction(function () use ($bike, $links, $last, $user, $removed): void {
            // No two refuellings may point at the same one, not even for a
            // moment, so the links that change are let go of first.
            foreach ($links as [$refueling, $previous]) {
                if ($refueling->getPreviousRefueling() !== $previous) {
                    $refueling->linkAfter(null, $user);
                }
                $this->entityManager->persist($refueling);
            }
            $bike->refuelingsRelinked($last);
            $this->entityManager->flush();

            if ($removed !== null) {
                $this->entityManager->remove($removed);
                $this->entityManager->flush();
            }

            foreach ($links as [$refueling, $previous]) {
                $refueling->linkAfter($previous, $user);
            }
            $this->entityManager->flush();
        });
    }
}
