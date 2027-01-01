<?php

namespace App\Workshop;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\User\User;
use App\Entity\Workshop\VehicleShare;
use App\Entity\Workshop\Workshop;
use App\Repository\Workshop\VehicleShareRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The service book of a vehicle that its owner shares with a workshop: who
 * may see it and write in it, and how sharing starts and ends.
 *
 * Only the owner of a vehicle shares it, one vehicle at a time, and can stop
 * at any moment. The workshop then sees the services, the plan and what kind
 * of vehicle it is, and records services of its own. What others were paid,
 * refuellings, reminders and the purchase stay with the owner.
 */
final class SharedBook
{
    public function __construct(private readonly EntityManagerInterface $entityManager, private readonly VehicleShareRepository $shares)
    {
    }

    /**
     * Whether the user can open the book of the vehicle for the workshop and
     * record a service in it.
     */
    public function isOpenTo(?UserInterface $user, Bike $bike, Workshop $workshop): bool
    {
        return $user instanceof User
            && $workshop->isOwnedBy($user)
            && $bike->getOwner()->getIsActive()
            && $this->shares->between($bike, $workshop) !== null;
    }

    /**
     * Whether the user can see all of one service and correct it: the owner
     * of the vehicle always, and the workshop that recorded it for as long as
     * the vehicle is shared with it.
     */
    public function canManage(?UserInterface $user, Maintenance $service): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return self::owns($user, $service->getBike())
            || ($service->getRecordedBy() !== null && $this->isOpenTo($user, $service->getBike(), $service->getRecordedBy()));
    }

    public static function owns(?UserInterface $user, Bike $bike): bool
    {
        return $user instanceof User && $bike->getOwner()->getId()->equals($user->getId());
    }

    /**
     * Shares exactly these vehicles of the rider with the workshop, and no
     * others. The rider can then also choose it on the form of a service.
     *
     * @param list<string> $chosen ids of vehicles; any that are not the rider's are ignored
     */
    public function share(User $rider, Workshop $workshop, array $chosen): void
    {
        $workshop->addClient($rider, $rider);

        $shared = [];
        foreach ($this->shares->ofRider($rider, $workshop) as $share) {
            $id = $share->getBike()->getId()->toString();
            if (in_array($id, $chosen, true)) {
                $shared[$id] = true;
            } else {
                $this->entityManager->remove($share);
            }
        }
        foreach ($rider->getBikes() as $bike) {
            $id = $bike->getId()->toString();
            if (in_array($id, $chosen, true) && ! isset($shared[$id])) {
                $this->entityManager->persist(new VehicleShare($bike, $workshop, $rider));
            }
        }
        $this->entityManager->flush();
    }

    /**
     * The rider has nothing to do with the workshop any more. What was
     * recorded there stays in the book.
     */
    public function leave(User $rider, Workshop $workshop): void
    {
        foreach ($this->shares->ofRider($rider, $workshop) as $share) {
            $this->entityManager->remove($share);
        }
        $workshop->removeClient($rider, $rider);
        $this->entityManager->flush();
    }

    /**
     * The workshop no longer looks after the vehicle.
     */
    public function giveBack(Bike $bike, Workshop $workshop): void
    {
        $share = $this->shares->between($bike, $workshop);
        if ($share !== null) {
            $this->entityManager->remove($share);
            $this->entityManager->flush();
        }
    }
}
