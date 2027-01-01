<?php

namespace App\Entity\MaintenanceTask;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Mapping\ClassMetadata;

class CreateMaintenanceTaskCommand
{	
	/** A task of the catalogue, or null for a job in words of its own. */
	public $task;
	public $cost;
	/** A note about the task, or else the words for what was done. */
	public $comment;
	
	public function __get($name) {
		return $this->$name;
	}
	
	public function __set($name, $value) {
		$this->$name = $value;
	}

	public static function loadValidatorMetadata(ClassMetadata $metadata): void
	{
		$metadata->addConstraint(new Assert\Callback('validateTask'));
		$metadata->addPropertyConstraint('comment', new Assert\Length([
			'max' => 2048,
			'maxMessage' => 'maintenance.note_too_long',
		]));
		$metadata->addPropertyConstraint('cost', new Assert\GreaterThanOrEqual([
			'value' => 0,
			'message' => 'maintenance.task_cost_non_negative',
		]));
	}

	public function validateTask(ExecutionContextInterface $context): void
	{
		if ($this->task === null && MaintenanceTask::plain($this->comment) === '') {
			$context->buildViolation('maintenance.task_required')->atPath('task')->addViolation();
		}
	}
}
