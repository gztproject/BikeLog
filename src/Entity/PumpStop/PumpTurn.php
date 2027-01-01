<?php

namespace App\Entity\PumpStop;

use App\Entity\Bike\Bike;
use App\Entity\Refueling\Refueling;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/**
 * One vehicle that was filled during a stop, and what the pump showed when
 * its turn was over. It can be the vehicle of somebody else, who has a name
 * here or not even that.
 *
 * @ORM\Entity
 * @ORM\Table(name="pump_turn")
 */
class PumpTurn
{
    /**
     * @ORM\Id()
     * @ORM\Column(type="uuid")
     */
    private $id;

    /**
     * @ORM\ManyToOne(targetEntity="App\Entity\PumpStop\PumpStop", inversedBy="turns")
     * @ORM\JoinColumn(nullable=false, onDelete="CASCADE")
     */
    private $stop;

    /**
     * @ORM\Column(type="smallint")
     */
    private $position;

    /**
     * Whether it is a vehicle of the rider who entered the stop, also when that vehicle was deleted since.
     *
     * @ORM\Column(type="boolean")
     */
    private $isOwn;

    /**
     * @ORM\ManyToOne(targetEntity="App\Entity\Bike\Bike")
     * @ORM\JoinColumn(nullable=true, onDelete="SET NULL")
     */
    private $bike;

    /**
     * @ORM\Column(type="string", length=100)
     */
    private $name;

    /**
     * @ORM\Column(type="integer", nullable=true)
     */
    private $odometer;

    /**
     * What the pump showed when this vehicle was full, in litres from the beginning of the stop.
     *
     * @ORM\Column(type="decimal", precision=7, scale=2, nullable=true)
     */
    private $reading;

    /**
     * @ORM\Column(type="boolean")
     */
    private $isTankFull;

    /**
     * @ORM\Column(type="boolean")
     */
    private $followsOn;

    /**
     * What became of it.
     *
     * @ORM\OneToOne(targetEntity="App\Entity\Refueling\Refueling")
     * @ORM\JoinColumn(nullable=true, onDelete="SET NULL")
     */
    private $refueling;

    public function __construct(PumpStop $stop, int $position, PumpTurnCommand $command)
    {
        $this->id = Uuid::uuid6();
        $this->stop = $stop;
        $this->position = $position;
        $this->take($command);
    }

    public function take(PumpTurnCommand $command): void
    {
        $this->isOwn = $command->isOwn;
        $this->bike = $command->bike;
        $this->name = $command->name;
        $this->odometer = $command->odometer;
        $this->reading = $command->reading;
        $this->isTankFull = $command->isTankFull;
        $this->followsOn = $command->followsOn;
        $this->refueling = null;
    }

    /**
     * Whether nothing is known of it but what the pump showed: somebody who was done before the rider came.
     */
    public function isOnlyAReading(): bool
    {
        return ! $this->isOwn && $this->name === '' && $this->odometer === null && $this->isTankFull;
    }

    public function became(Refueling $refueling): void
    {
        $this->refueling = $refueling;
    }

    public function getId(): UuidInterface
    {
        return $this->id;
    }

    public function getStop(): PumpStop
    {
        return $this->stop;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function isOwn(): bool
    {
        return $this->isOwn;
    }

    public function getBike(): ?Bike
    {
        return $this->bike;
    }

    /**
     * Whose vehicle it is when it is not the rider's own. Can be empty.
     */
    public function getName(): string
    {
        return $this->name;
    }

    public function getOdometer(): ?int
    {
        return $this->odometer;
    }

    public function getReading(): ?float
    {
        return $this->reading;
    }

    public function isTankFull(): bool
    {
        return $this->isTankFull;
    }

    public function followsOn(): bool
    {
        return $this->followsOn;
    }

    public function getRefueling(): ?Refueling
    {
        return $this->refueling;
    }
}
