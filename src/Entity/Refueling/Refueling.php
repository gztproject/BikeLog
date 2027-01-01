<?php

namespace App\Entity\Refueling;

use Doctrine\ORM\Mapping as ORM;
use App\Entity\Base\AggregateBaseWithComment;
use App\Entity\Bike\Bike;
use App\Entity\User\User;
use App\Refueling\Currencies;

/**
 *
 * @ORM\Entity(repositoryClass="App\Repository\Refueling\RefuelingRepository")
 */
class Refueling extends AggregateBaseWithComment {
	/**
	 *
	 * @ORM\Column(type="datetime")
	 */
	private $datetime;

	/**
	 *
	 * @ORM\Column(type="integer")
	 */
	private $odometer;

	/**
	 *
	 * @ORM\Column(type="decimal", precision=5, scale=2)
	 */
	private $fuelQuantity;

	/**
	 * In euros. Empty while a refuelling that was paid in another currency
	 * waits for it.
	 *
	 * @ORM\Column(type="decimal", precision=10, scale=2, nullable=true)
	 */
	private $price;

	/**
	 * What was paid when it was not euros, in the currency below. Both are
	 * empty for euros.
	 *
	 * @ORM\Column(type="decimal", precision=12, scale=2, nullable=true)
	 */
	private $paidAmount;

	/**
	 *
	 * @ORM\Column(type="string", length=3, nullable=true)
	 */
	private $paidCurrency;

	/**
	 *
	 * @ORM\ManyToOne(targetEntity="App\Entity\Bike\Bike", inversedBy="refuelings")
	 */
	private $bike;

	/**
	 *
	 * @ORM\OneToOne(targetEntity="App\Entity\Refueling\Refueling")
	 */
	private $previousRefueling;

	/**
	 *
	 * @ORM\Column(type="boolean")
	 */
	private $isTankFull;
	
	/**
	 *
	 * @ORM\Column(type="decimal", precision=9, scale=6, nullable=true)
	 */
	private $latitude;
	
	/**
	 * 
	 * @ORM\Column(type="decimal", precision=9, scale=6, nullable=true)
	 */
	private $longitude;

	/**
	 *
	 * @param CreateRefuelingCommand $c
	 * @param User $user
	 * @throws \Exception
	 */
	public function __construct(CreateRefuelingCommand $c, Bike $bike, ?Refueling $previousRefueling, User $user) {
		if ($user == null)
			throw new \Exception ( "Can't create entity without a user." );
		if ($c == null)
			throw new \Exception ( "Can't create entity without a command." );

		parent::__construct ( $user );
		$this->bike = $bike;
		$this->comment = $c->comment ?? "";
		$this->datetime = $c->datetime;
		$this->fuelQuantity = $c->getOwnFuelQuantity ();
		$this->isTankFull = $c->isTankFull;
		$this->odometer = $c->odometer;
		$this->pay ( $c );
		$this->previousRefueling = $c->isNotBreakingContinuum ? $previousRefueling : null;
		$this->latitude = $c->latitude;
		$this->longitude = $c->longitude;
	}

	/**
	 *
	 * @param Refueling $r
	 * @param User $user
	 * @throws Exception
	 * @return Refueling
	 */
	public function setPreviousRefueling(?Refueling $r, User $user): Refueling {
		parent::updateBase ( $user );
		if ($r != null) {
			if ($r->getDate () > $this->getDate ())
				throw new \Exception ( "Previous refueling date (" . $r->getDateTimeString () . ") is bigger
											than the current one (" . $this->getDateTimeString () . ")." );
			if ($r->getOdometer () > $this->getOdometer ())
				throw new \Exception ( "Previous odometer state (" . $r->getOdometer () . ") is bigger
											than the current odometer state (" . $this->getOdometer () . ")." );
		}
		$this->previousRefueling = $r;
		return $this;
	}

	/**
	 *
	 * @param UpdateRefuelingCommand $c
	 * @param User $user
	 * @throws \Exception
	 * @return Refueling
	 */
	public function update(UpdateRefuelingCommand $c, User $user): Refueling {
		if (! $c->datetime instanceof \DateTimeInterface)
			throw new \InvalidArgumentException ( "A refuelling needs a date." );
		if (! is_numeric ( $c->odometer ) || $c->odometer < 0)
			throw new \InvalidArgumentException ( "The odometer can't be negative." );
		if (! is_numeric ( $c->fuelQuantity ) || ! ($c->fuelQuantity > 0))
			throw new \InvalidArgumentException ( "The fuel quantity has to be above zero." );
		if (! is_numeric ( $c->price ) || $c->price < 0 || $c->euros < 0)
			throw new \InvalidArgumentException ( "The price can't be negative." );

		// The form records the day. On the same day the time that was recorded stays.
		if ($c->datetime->format ( 'Y-m-d' ) !== $this->datetime->format ( 'Y-m-d' ))
			$this->datetime = \DateTime::createFromInterface ( $c->datetime );
		$this->odometer = ( int ) $c->odometer;
		$this->fuelQuantity = $c->fuelQuantity;
		$this->pay ( $c );
		$this->isTankFull = ( bool ) $c->isTankFull;
		$this->comment = $c->comment ?? "";

		parent::updateBase ( $user );
		return $this;
	}

	private function pay(CreateRefuelingCommand $c): void {
		$isInEuros = $c->currency === Currencies::EURO;
		$this->price = $isInEuros ? $c->getOwnPrice () : $c->getOwnEuros ();
		$this->paidAmount = $isInEuros ? null : $c->getOwnPrice ();
		$this->paidCurrency = $isInEuros ? null : $c->currency;
	}

	/**
	 * Enters what a refuelling paid in another currency came to in euros.
	 */
	public function enterEuros(float $euros, User $user): void {
		if ($this->isPaidInEuros ())
			throw new \LogicException ( "It was paid in euros." );
		if ($euros < 0)
			throw new \InvalidArgumentException ( "The price can't be negative." );

		$this->price = $euros;
		parent::updateBase ( $user );
	}

	/**
	 * Puts this refuelling after another one in the chain, or at the start of
	 * a chain. Nothing is checked: RefuelingChain decides the order, and a
	 * distance that makes no sense simply gives no consumption.
	 *
	 * @param Refueling|null $previous
	 * @param User $user
	 */
	public function linkAfter(?Refueling $previous, User $user): void {
		if ($this->previousRefueling === $previous)
			return;

		$this->previousRefueling = $previous;
		parent::updateBase ( $user );
	}

	/**
	 *
	 * @return Bike
	 */
	public function getBike(): Bike {
		return $this->bike;
	}

	/**
	 *
	 * @deprecated Use getDate() instead.
	 * @return \DateTimeInterface
	 */
	public function getDatetime(): \DateTimeInterface {
		return $this->datetime;
	}

	/**
	 *
	 * @return \DateTimeInterface
	 */
	public function getDate(): \DateTimeInterface {
		return $this->datetime;
	}

	/**
	 *
	 * @return string
	 */
	public function getDateString(): string {
		return $this->datetime->format ( 'j. n. Y' );
	}

	/**
	 * The month it belongs to in a list, 2026-12.
	 */
	public function getMonth(): string {
		return $this->datetime->format ( 'Y-m' );
	}

	/**
	 *
	 * @return string
	 */
	public function getTimeString(): string {
		return $this->datetime->format ( 'H:i:s' );
	}

	/**
	 *
	 * @return string
	 */
	public function getDateTimeString(): string {
		return $this->datetime->format ( 'j. n. Y, H:i:s' );
	}

	/**
	 *
	 * @return int
	 */
	public function getOdometer(): int {
		return $this->odometer;
	}

	/**
	 *
	 * @return int|NULL
	 */
	public function getDistance(): ?int {
		if ($this->previousRefueling != null)
			return $this->getOdometer () - $this->previousRefueling->getOdometer ();
		return null;
	}

	/**
	 *
	 * @return Refueling|NULL
	 */
	public function getPreviousRefueling(): ?Refueling {
		return $this->previousRefueling;
	}

	/**
	 *
	 * @return float
	 */
	public function getFuelQuantity(): float {
		return $this->fuelQuantity;
	}

	/**
	 * In euros; null while it is not known.
	 *
	 * @return float|NULL
	 */
	public function getPrice(): ?float {
		return $this->price;
	}

	public function isPaidInEuros(): bool {
		return $this->paidCurrency === null;
	}

	/**
	 * What was paid at the pump, in getPaidCurrency().
	 */
	public function getPaidAmount(): float {
		return ( float ) ($this->isPaidInEuros () ? $this->price : $this->paidAmount);
	}

	public function getPaidCurrency(): string {
		return $this->paidCurrency ?? Currencies::EURO;
	}

	/**
	 * Litres that went in since the tank was last full, this refuelling
	 * included; null when it measures nothing.
	 *
	 * @return float|NULL
	 */
	public function getMeasuredFuel(): ?float {
		return $this->measure () ['fuel'] ?? null;
	}

	/**
	 * Kilometres since the tank was last full; null when it measures nothing.
	 *
	 * @return int|NULL
	 */
	public function getMeasuredDistance(): ?int {
		return $this->measure () ['distance'] ?? null;
	}

	/**
	 * Litres per 100 km since the tank was last full.
	 *
	 * @return float|NULL
	 */
	public function getConsumption(): ?float {
		$measured = $this->measure ();
		if ($measured === null)
			return null;
		return $measured ['fuel'] / ($measured ['distance'] / 100.00);
	}
	
	/**
	 *
	 * @return float|NULL
	 */
	public function getRange(): ?float {
		$consumption = $this->getConsumption ();
		if ($consumption === null || $consumption <= 0)
			return null;
		return ($this->getBike()->getFuelTankSize() / $consumption) * 100.00;
	}

	/**
	 * What was used since the tank was last full.
	 *
	 * Only filling the tank to the top tells that: it puts back exactly what
	 * was used since the previous full tank. A partial refuelling measures
	 * nothing by itself, its litres count with the next full one. When a
	 * refuelling in between was not recorded, the litres are not known, and
	 * measuring starts again from the next full tank.
	 *
	 * @return array{fuel: float, distance: int}|null
	 */
	private function measure(): ?array {
		if (! $this->isTankFull)
			return null;

		$fuel = 0.0;
		$at = $this;
		do {
			$fuel += $at->getFuelQuantity ();
			$at = $at->getPreviousRefueling ();
			if ($at === null)
				return null;
		} while ( ! $at->isTankFull () );

		$distance = $this->getOdometer () - $at->getOdometer ();

		return $distance > 0 ? [ 'fuel' => $fuel, 'distance' => $distance ] : null;
	}
	
	public function getLatitude(): ?float{
	    return $this->latitude;
	}
	
	public function getLongitude(): ?float{
	    return $this->longitude;
	}

	/**
	 *
	 * @return bool
	 */
	public function isTankFull(): bool {
	    return $this->isTankFull;
	}

	/**
	 * Whether its consumption says something by itself, to compare it with the
	 * average. How full "full" is differs by a little each time; on a few
	 * litres that little is most of the result.
	 *
	 * @param float $minimumFuelQuantity
	 * @return bool
	 */
	public function isStatisticallyRelevant(float $minimumFuelQuantity = 0.0): bool {
		$fuel = $this->getMeasuredFuel ();
		return $fuel !== null && $fuel >= $minimumFuelQuantity;
	}

	/**
	 *
	 * @return string
	 */
	public function __toString(): string {
		return "Refueling: " . $this->getDateString () . ", " . $this->getOdometer () . " km, " . $this->getFuelQuantity () . " l.";
	}
}
