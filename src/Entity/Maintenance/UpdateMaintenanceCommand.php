<?php

namespace App\Entity\Maintenance;

use App\Entity\Bike\OdometerRange;
use App\Entity\MaintenanceTask\CreateMaintenanceTaskCommand;
use App\Entity\MaintenanceTask\MaintenanceTask;
use DateTimeInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class UpdateMaintenanceCommand extends CreateMaintenanceCommand
{
	/**
	 * The maintenance entry that is being corrected.
	 *
	 * @var Maintenance
	 */
	public $maintenance;

	/**
	 * The values of a maintenance entry as it stands, to correct them. The
	 * tasks are in the order Maintenance::update() expects them back in.
	 */
	public static function from(Maintenance $maintenance): self
	{
		$command = new self();
		$command->maintenance = $maintenance;
		$command->bike = $maintenance->getBike();
		$command->workshop = $maintenance->getWorkshop();
		$command->date = \DateTime::createFromInterface($maintenance->getDate());
		$command->odometer = $maintenance->getOdometer();
		$command->spentTime = $maintenance->getSpentTime();
		$command->unspecifiedCosts = $maintenance->getUnspecifiedCosts();
		$command->comment = $maintenance->getComment();
		$command->maintenanceTaskCommands = [];
		foreach ($maintenance->getTasksInOrder() as $maintenanceTask) {
			$taskCommand = new CreateMaintenanceTaskCommand();
			$taskCommand->task = $maintenanceTask->getTask();
			$taskCommand->cost = $maintenanceTask->getCost();
			$taskCommand->comment = MaintenanceTask::plain($maintenanceTask->getComment());
			$command->maintenanceTaskCommands[] = $taskCommand;
		}

		return $command;
	}

	/**
	 * The odometer has to fit between what is recorded on the days before
	 * and after. A reading and a day that did not change are not judged
	 * again: an entry from before this rule has to stay correctable.
	 */
	public function validateOdometer(ExecutionContextInterface $context): void
	{
		if (! $this->maintenance instanceof Maintenance || ! is_numeric($this->odometer) || ! $this->date instanceof DateTimeInterface || ! OdometerRange::isDayKnown($context, 'date')) {
			return;
		}

		$sameDay = $this->date->format('Y-m-d') === $this->maintenance->getDate()->format('Y-m-d');
		if ($sameDay && (int) $this->odometer === $this->maintenance->getOdometer()) {
			return;
		}

		OdometerRange::check($context, $this->maintenance->getBike()->getOdometerBoundsOn($this->date, $this->maintenance), (int) $this->odometer);
	}
}
