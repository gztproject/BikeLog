<?php

namespace App\Entity\Workshop;

use App\Entity\Base\AggregateBase;
use App\Entity\Bike\Bike;
use App\Entity\User\User;
use Doctrine\ORM\Mapping as ORM;

/**
 * A vehicle whose owner shares its service book with a workshop. As long as
 * it is there, the workshop sees the book and can record services in it.
 *
 * @ORM\Entity(repositoryClass="App\Repository\Workshop\VehicleShareRepository")
 * @ORM\Table(name="vehicle_share", uniqueConstraints={@ORM\UniqueConstraint(name="uniq_vehicle_share", columns={"bike_id", "workshop_id"})})
 */
class VehicleShare extends AggregateBase
{
    /**
     * @ORM\ManyToOne(targetEntity="App\Entity\Bike\Bike")
     * @ORM\JoinColumn(nullable=false)
     */
    private $bike;

    /**
     * @ORM\ManyToOne(targetEntity="App\Entity\Workshop\Workshop")
     * @ORM\JoinColumn(nullable=false)
     */
    private $workshop;

    public function __construct(Bike $bike, Workshop $workshop, User $user)
    {
        if (! $bike->getOwner()->getId()->equals($user->getId())) {
            throw new \LogicException('Only its owner can share a vehicle.');
        }
        if ($workshop->isOwnedBy($user)) {
            throw new \LogicException('A vehicle is not shared with a workshop of its owner.');
        }

        parent::__construct($user);
        $this->bike = $bike;
        $this->workshop = $workshop;
    }

    public function getBike(): Bike
    {
        return $this->bike;
    }

    public function getWorkshop(): Workshop
    {
        return $this->workshop;
    }
}
