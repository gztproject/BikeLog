<?php

namespace App\Entity\MaintenanceTask;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use App\Entity\Base\AggregateBaseWithComment;
use App\Entity\User\User;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Task\Task;

/**
 *
 * @ORM\Entity(repositoryClass="App\Repository\MaintenanceTask\MaintenanceTaskRepository")
 */
class MaintenanceTask extends AggregateBaseWithComment {

	/**
	 *
	 * @ORM\ManyToOne(targetEntity="App\Entity\Maintenance\Maintenance", inversedBy="maintenanceTasks")
	 */
	private $maintenance;

	/**
	 *
	 * @ORM\ManyToOne(targetEntity="App\Entity\Task\Task")
	 */
	private $task;
			
	/**
	 *
	 * @ORM\Column(type="decimal", precision=10, scale=2)
	 */
	private $cost;

	/**
	 *
	 * @param CreateMaintenanceTaskCommand $c
	 * @param User $user
	 * @throws \Exception
	 */
	public function __construct(CreateMaintenanceTaskCommand $c, Maintenance $maintenance, User $user) {
		if ($user == null)
			throw new \Exception ( "Can't create entity without a user." );
		if ($c == null)
			throw new \Exception ( "Can't create entity without a command." );
		if ($c->cost !== null && (! is_numeric ( $c->cost ) || ! ($c->cost >= 0)))
			throw new \InvalidArgumentException ( "Task cost can't be negative." );

		parent::__construct ( $user );
		$this->maintenance = $maintenance;
		$this->task = $c->task;
		// Left empty means that it cost nothing.
		$this->cost = $c->cost ?? 0;
		$this->comment = $c->comment;
	}
	
	/**
	 * 
	 * @param UpdateMaintenanceTaskCommand $c
	 * @param User $user
	 * @throws \Exception
	 * @return MaintenanceTask
	 */
	public function update(CreateMaintenanceTaskCommand $c, User $user): MaintenanceTask {
		if ($c->task === null)
			throw new \InvalidArgumentException ( "A maintenance task needs a task." );
		if ($c->cost !== null && (! is_numeric ( $c->cost ) || ! ($c->cost >= 0)))
			throw new \InvalidArgumentException ( "Task cost can't be negative." );

		// Nothing changed: it keeps saying who recorded it and when.
		if ($this->task === $c->task && ( float ) $this->cost === ( float ) $c->cost)
			return $this;

		$this->task = $c->task;
		// Left empty means that it cost nothing.
		$this->cost = $c->cost ?? 0;
		parent::updateBase ( $user );
		return $this;
	}
	
	/**
	 * 
	 * @return Maintenance
	 */
	public function getMaintenance(): Maintenance{
		return $this->maintenance;
	}
	
	/**
	 * 
	 * @return Task
	 */
	public function getTask(): Task{
		return $this->task;
	}
	
	/**
	 * What was done, in the given language.
	 *
	 * @param string|null $locale
	 * @return string
	 */
	public function getDescription(?string $locale = null): string
	{
	    return $this->getTask()->getLocalizedName($locale);
	}
	
	/**
	 *
	 * @return float
	 */
	public function getCost(): float {
		return $this->cost;
	}	
}
