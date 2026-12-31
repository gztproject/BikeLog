<?php

namespace App\Entity\Bike;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Mapping\ClassMetadata;

class UpdateBikeCommand extends CreateBikeCommand
{
	/**
	 * The vehicle that is being corrected.
	 *
	 * @var Bike
	 */
	public $bike;

	/**
	 * The values of a vehicle as it stands, to correct them.
	 */
	public static function from(Bike $bike): self
	{
		$command = new self();
		$command->bike = $bike;
		$command->owner = $bike->getOwner();
		$command->model = $bike->getModel();
		$command->kind = $bike->getKind();
		$command->nickname = $bike->getNickname();
		$command->purchasePrice = $bike->getPurchasePrice();
		$command->purchaseOdometer = $bike->getPurchaseOdometer();
		$command->purchaseDate = \DateTime::createFromInterface($bike->getPurchaseDate());
		$command->year = $bike->getYear();
		$command->vin = $bike->getVin();
		$command->fuelTanksize = $bike->getOwnFuelTankSize();
		$command->colour = $bike->getColour();

		return $command;
	}

	public static function loadValidatorMetadata(ClassMetadata $metadata): void
	{
		$metadata->addConstraint(new Assert\Callback('validatePurchaseOdometer'));
	}

	/**
	 * Every entry was checked against the reading at purchase, so that
	 * reading cannot move above the lowest one recorded.
	 */
	public function validatePurchaseOdometer(ExecutionContextInterface $context): void
	{
		if (! $this->bike instanceof Bike || ! is_numeric($this->purchaseOdometer)) {
			return;
		}

		$lowest = $this->bike->getLowestRecordedOdometer();
		if ((int) $this->purchaseOdometer === $this->bike->getPurchaseOdometer() || $lowest === null || (int) $this->purchaseOdometer <= $lowest) {
			return;
		}

		$context->buildViolation('bike.purchase_odometer_above_recorded')
			->setParameter('%maximum%', (string) $lowest)
			->atPath('purchaseOdometer')
			->addViolation();
	}
}
