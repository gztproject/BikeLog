<?php

namespace App\Entity\Refueling;

use App\Entity\Bike\OdometerRange;
use App\Refueling\Currencies;
use DateTimeInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Mapping\ClassMetadata;

class CreateRefuelingCommand
{	
	public $datetime;
	public $odometer;
	public $fuelQuantity;
	public $price;
	public $bike;
	public $isTankFull;
	public $isNotBreakingContinuum;
	public $comment;
	public $latitude;
	public $longitude;

	/** What the price is in. */
	public $currency = Currencies::EURO;

	/** What a price in another currency came to in euros, when that is known already. */
	public $euros;

	/**
	 * What the pump showed when the turn of this vehicle came, in litres,
	 * when somebody filled before it and the pump went on counting. The fuel
	 * and the price are then what the pump showed at the end, for everybody
	 * together. Empty when the pump began at zero.
	 */
	public $pumpStart;

	/**
	 * Whether it may have happened before the latest one of the same day. At
	 * the pump a lower odometer is a slip of the finger. One that waited to
	 * be sent or corrected can be the earlier of two on that day.
	 */
	public $isLate = false;
	
	public function __get($name) {
		return $this->$name;
	}
	
	public function __set($name, $value) {
		$this->$name = $value;
	}

	/**
	 * The fuel that went into this vehicle.
	 */
	public function getOwnFuelQuantity() {
		if ($this->pumpStart === null)
			return $this->fuelQuantity;

		return (self::hundredths ( $this->fuelQuantity ) - self::hundredths ( $this->pumpStart )) / 100;
	}

	/**
	 * What the fuel of this vehicle cost, in its currency. A litre costs the same for
	 * everybody, so the reading in litres is enough to tell. Whoever was
	 * before gets the rest, and nothing is lost to rounding.
	 * assets/js/refueling/figures.js shows the same while it is typed in.
	 */
	public function getOwnPrice() {
		return $this->ownPart ( $this->price );
	}

	/**
	 * The same in euros, when it was paid in another currency; null while it
	 * is not known.
	 */
	public function getOwnEuros() {
		return $this->euros === null ? null : $this->ownPart ( $this->euros );
	}

	private function ownPart($amount) {
		$litres = self::hundredths ( $this->fuelQuantity );
		if ($this->pumpStart === null || $litres <= 0)
			return $amount;

		$paid = self::hundredths ( $amount );
		$before = intdiv ( 2 * $paid * self::hundredths ( $this->pumpStart ) + $litres, 2 * $litres );

		return ($paid - $before) / 100;
	}

	private static function hundredths($value): int {
		return ( int ) round ( ( float ) $value * 100 );
	}

	public static function loadValidatorMetadata(ClassMetadata $metadata): void
	{
		$metadata->addPropertyConstraint('datetime', new Assert\NotNull([
			'message' => 'refueling.datetime_required',
		]));
		$metadata->addPropertyConstraint('bike', new Assert\NotNull([
			'message' => 'refueling.bike_required',
		]));
		$metadata->addPropertyConstraint('odometer', new Assert\NotNull([
			'message' => 'refueling.odometer_required',
		]));
		$metadata->addPropertyConstraint('odometer', new Assert\Type([
			'type' => 'numeric',
			'message' => 'refueling.odometer_numeric',
		]));
		$metadata->addPropertyConstraint('odometer', new Assert\GreaterThanOrEqual([
			'value' => 0,
			'message' => 'refueling.odometer_non_negative',
		]));
		$metadata->addPropertyConstraint('fuelQuantity', new Assert\NotNull([
			'message' => 'refueling.fuel_quantity_required',
		]));
		$metadata->addPropertyConstraint('fuelQuantity', new Assert\Positive([
			'message' => 'refueling.fuel_quantity_positive',
		]));
		$metadata->addPropertyConstraint('price', new Assert\NotNull([
			'message' => 'refueling.price_required',
		]));
		$metadata->addPropertyConstraint('price', new Assert\GreaterThanOrEqual([
			'value' => 0,
			'message' => 'refueling.price_non_negative',
		]));
		$metadata->addPropertyConstraint('currency', new Assert\NotNull([
			'message' => 'refueling.currency_required',
		]));
		$metadata->addPropertyConstraint('currency', new Assert\Choice([
			'choices' => Currencies::OFFERED,
			'message' => 'refueling.currency_required',
		]));
		$metadata->addPropertyConstraint('euros', new Assert\GreaterThanOrEqual([
			'value' => 0,
			'message' => 'refueling.price_non_negative',
		]));
		$metadata->addPropertyConstraint('pumpStart', new Assert\GreaterThanOrEqual([
			'value' => 0,
			'message' => 'refueling.pump_start_non_negative',
		]));
		$metadata->addConstraint(new Assert\Callback('validateOdometer'));
		$metadata->addConstraint(new Assert\Callback('validatePumpStart'));
	}

	/**
	 * Whether it is the earlier one of two on the same day.
	 */
	public function isBefore(Refueling $latest): bool
	{
		return $this->isLate
			&& $this->datetime->format('Y-m-d') === $latest->getDate()->format('Y-m-d')
			&& (int) $this->odometer < $latest->getOdometer();
	}

	public function validatePumpStart(ExecutionContextInterface $context): void
	{
		// Without a reading at the end there is nothing to compare with, and that is said already.
		if (! is_numeric($this->pumpStart) || ! is_numeric($this->fuelQuantity) || $this->fuelQuantity <= 0) {
			return;
		}

		if ($this->getOwnFuelQuantity() <= 0) {
			$context->buildViolation('refueling.pump_start_too_high')
				->atPath('pumpStart')
				->addViolation();
		}
	}

	public function validateOdometer(ExecutionContextInterface $context): void
	{
		if ($this->bike == null || ! is_numeric($this->odometer) || ! OdometerRange::isDayKnown($context, 'datetime')) {
			return;
		}

		$minimumOdometer = $this->bike->getPurchaseOdometer();
		$lastRefueling = $this->bike->getLastRefueling();
		$isNewerThanLastRefueling = $lastRefueling != null
			&& $this->datetime instanceof DateTimeInterface
			&& $this->datetime >= $lastRefueling->getDate()
			&& ! $this->isBefore($lastRefueling);

		if ($isNewerThanLastRefueling) {
			$minimumOdometer = max($minimumOdometer, $lastRefueling->getOdometer());
		}

		if ((int) $this->odometer < $minimumOdometer) {
			$message = $isNewerThanLastRefueling
				? 'refueling.odometer_below_latest'
				: 'refueling.odometer_below_purchase';

			$context->buildViolation($message)
				->setParameter('%minimum%', (string) $minimumOdometer)
				->atPath('odometer')
				->addViolation();

			return;
		}

		// Entered for a day in the past: it has to fit between what is recorded around that day.
		if ($lastRefueling != null && ! $isNewerThanLastRefueling && $this->datetime instanceof DateTimeInterface) {
			OdometerRange::check($context, $this->bike->getOdometerBoundsOn($this->datetime), (int) $this->odometer);
		}
	}
}
