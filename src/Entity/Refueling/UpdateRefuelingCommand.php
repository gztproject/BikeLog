<?php

namespace App\Entity\Refueling;

use App\Entity\Bike\OdometerRange;
use DateTimeInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class UpdateRefuelingCommand extends CreateRefuelingCommand
{
	/**
	 * The refuelling that is being corrected.
	 *
	 * @var Refueling
	 */
	public $refueling;

	/**
	 * The values of a refuelling as it stands, to correct them.
	 *
	 * @param bool $continues whether it follows on from the refuelling before it
	 */
	public static function from(Refueling $refueling, bool $continues): self {
		$command = new self ();
		$command->refueling = $refueling;
		$command->bike = $refueling->getBike ();
		$command->datetime = \DateTime::createFromInterface ( $refueling->getDate () );
		$command->odometer = $refueling->getOdometer ();
		$command->fuelQuantity = $refueling->getFuelQuantity ();
		$command->price = $refueling->getPaidAmount ();
		$command->currency = $refueling->getPaidCurrency ();
		$command->euros = $refueling->isPaidInEuros () ? null : $refueling->getPrice ();
		$command->isTankFull = $refueling->isTankFull ();
		$command->isNotBreakingContinuum = $continues;
		$command->comment = $refueling->getComment ();
		$command->latitude = $refueling->getLatitude ();
		$command->longitude = $refueling->getLongitude ();

		return $command;
	}

	/**
	 * The odometer has to fit between what is recorded on the days before
	 * and after. A reading and a day that did not change are not judged
	 * again: an entry from before this rule has to stay correctable.
	 */
	public function validateOdometer(ExecutionContextInterface $context): void {
		if (! $this->refueling instanceof Refueling || ! is_numeric ( $this->odometer ) || ! $this->datetime instanceof DateTimeInterface || ! OdometerRange::isDayKnown ( $context, 'datetime' )) {
			return;
		}

		$sameDay = $this->datetime->format ( 'Y-m-d' ) === $this->refueling->getDate ()->format ( 'Y-m-d' );
		if ($sameDay && ( int ) $this->odometer === $this->refueling->getOdometer ()) {
			return;
		}

		OdometerRange::check ( $context, $this->refueling->getBike ()->getOdometerBoundsOn ( $this->datetime, $this->refueling ), ( int ) $this->odometer );
	}
}
