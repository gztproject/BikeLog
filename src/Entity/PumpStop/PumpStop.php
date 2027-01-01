<?php

namespace App\Entity\PumpStop;

use App\Entity\Base\AggregateBase;
use App\Entity\Bike\Bike;
use App\Entity\User\User;
use App\Refueling\Currencies;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Uuid;

/**
 * One stop at a pump, as it was entered: when, where, what the pump showed
 * and for which vehicles, in the order they were filled.
 *
 * It becomes a refuelling for each vehicle of the rider once everything is
 * there and fits (App\PumpStop\PumpStops). Until then it waits, and nothing
 * else in the app knows of it.
 *
 * Its id comes from the phone that entered it, so that one that is sent
 * twice, because the answer got lost, is there only once.
 *
 * @ORM\Entity(repositoryClass="App\Repository\PumpStop\PumpStopRepository")
 * @ORM\Table(name="pump_stop")
 */
class PumpStop extends AggregateBase
{
    /**
     * The day, with the time when it was entered on the day itself.
     *
     * @ORM\Column(type="datetime")
     */
    private $happenedOn;

    /**
     * @ORM\Column(type="decimal", precision=9, scale=6, nullable=true)
     */
    private $latitude;

    /**
     * @ORM\Column(type="decimal", precision=9, scale=6, nullable=true)
     */
    private $longitude;

    /**
     * What the pump showed at the end, for everybody together.
     *
     * @ORM\Column(type="decimal", precision=12, scale=2, nullable=true)
     */
    private $paid;

    /**
     * @ORM\Column(type="string", length=3)
     */
    private $currency;

    /**
     * What that came to in euros, when it was paid in another currency and is known already.
     *
     * @ORM\Column(type="decimal", precision=10, scale=2, nullable=true)
     */
    private $euros;

    /**
     * @ORM\Column(type="text")
     */
    private $comment;

    /**
     * @ORM\Column(type="boolean")
     */
    private $isWaiting = true;

    /**
     * @ORM\OneToMany(targetEntity="App\Entity\PumpStop\PumpTurn", mappedBy="stop", cascade={"persist", "remove"}, orphanRemoval=true)
     * @ORM\OrderBy({"position" = "ASC"})
     */
    private $turns;

    /**
     * What was photographed at the pump, to enter the figures from later.
     *
     * @ORM\OneToMany(targetEntity="App\Entity\PumpStop\PumpPhoto", mappedBy="stop", cascade={"persist", "remove"}, orphanRemoval=true)
     * @ORM\OrderBy({"position" = "ASC"})
     */
    private $photos;

    /**
     * Whether the photos stay once the figures are there.
     *
     * @ORM\Column(type="boolean", options={"default": false})
     */
    private $keepsPhotos = false;

    public function __construct(PumpStopCommand $command, User $user)
    {
        parent::__construct($user);
        $this->id = Uuid::fromString($command->id);
        $this->turns = new ArrayCollection();
        $this->photos = new ArrayCollection();
        $this->take($command);
    }

    /**
     * Enters it anew. What became of it is set again by the caller (App\PumpStop\PumpStops).
     */
    public function correct(PumpStopCommand $command, User $user): void
    {
        $this->take($command);
        $this->updateBase($user);
    }

    /**
     * What everybody together paid in another currency came to.
     */
    public function enterEuros(float $euros, User $user): void
    {
        $this->euros = $euros;
        $this->updateBase($user);
    }

    private function take(PumpStopCommand $command): void
    {
        $this->happenedOn = $command->happenedOn;
        $this->latitude = $command->latitude;
        $this->longitude = $command->longitude;
        $this->paid = $command->paid;
        $this->currency = $command->currency;
        $this->euros = $command->currency === Currencies::EURO ? null : $command->euros;
        $this->comment = $command->comment;
        $this->keepsPhotos = $command->keepsPhotos;

        $there = $this->turns->getValues();
        foreach ($command->turns as $position => $turn) {
            if (isset($there[$position])) {
                $there[$position]->take($turn);
            } else {
                $this->turns->add(new PumpTurn($this, $position, $turn));
            }
        }
        foreach (array_slice($there, count($command->turns)) as $left) {
            $this->turns->removeElement($left);
        }
    }

    public function becameRefuellings(): void
    {
        $this->isWaiting = false;
    }

    public function isWaiting(): bool
    {
        return $this->isWaiting;
    }

    public function isOf(User $user): bool
    {
        return $this->createdBy->getId()->equals($user->getId());
    }

    public function getHappenedOn(): \DateTimeInterface
    {
        return $this->happenedOn;
    }

    /**
     * Whether the time of the day is known as well.
     */
    public function hasTime(): bool
    {
        return $this->getTime() !== null;
    }

    public function getTime(): ?string
    {
        $time = $this->happenedOn->format('H:i');

        return $time === '00:00' ? null : $time;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function getPaid(): ?float
    {
        return $this->paid;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getEuros(): ?float
    {
        return $this->euros;
    }

    public function getComment(): string
    {
        return $this->comment;
    }

    /**
     * @return Collection<int, PumpTurn> in the order they were filled
     */
    public function getTurns(): Collection
    {
        return $this->turns;
    }

    /**
     * @return list<PumpTurn> those of the rider who entered it
     */
    public function getOwnTurns(): array
    {
        return array_values($this->turns->filter(static fn (PumpTurn $turn): bool => $turn->isOwn())->toArray());
    }

    /**
     * Whether nothing is known yet but when and where: the figures are on its
     * photos.
     */
    public function isWithoutFigures(): bool
    {
        return $this->paid === null
            && ! $this->turns->exists(static fn (int $key, PumpTurn $turn): bool => $turn->getReading() !== null || $turn->getOdometer() !== null);
    }

    /**
     * @return Collection<int, PumpPhoto> in the order they were taken
     */
    public function getPhotos(): Collection
    {
        return $this->photos;
    }

    public function keepsPhotos(): bool
    {
        return $this->keepsPhotos;
    }

    public function addPhoto(string $id, string $type, User $user): PumpPhoto
    {
        $last = $this->photos->last();
        $photo = new PumpPhoto($id, $this, $last === false ? 1 : $last->getPosition() + 1, $type, $user);
        $this->photos->add($photo);

        return $photo;
    }

    /**
     * Lets go of the photos. The caller deletes the files once that is saved.
     *
     * @return list<PumpPhoto> that were there
     */
    public function leavePhotos(): array
    {
        $photos = $this->photos->getValues();
        $this->photos->clear();

        return $photos;
    }

    public function isAbout(Bike $bike): bool
    {
        return $this->turns->exists(static fn (int $key, PumpTurn $turn): bool => $turn->getBike() === $bike);
    }
}
