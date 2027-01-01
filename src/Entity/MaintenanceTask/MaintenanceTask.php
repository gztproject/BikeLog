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
 * One job of a service: a task of the catalogue with a note about it, such as
 * the make and the size of a tyre, or something that is no task there, in the
 * words of whoever did it. The comment holds the note, or those words.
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
	 * Null for a job in words of its own.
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
		self::check ( $c );

		parent::__construct ( $user );
		$this->maintenance = $maintenance;
		$this->task = $c->task;
		// Left empty means that it cost nothing.
		$this->cost = $c->cost ?? 0;
		$this->comment = self::plain ( $c->comment );
	}
	
	/**
	 * 
	 * @param UpdateMaintenanceTaskCommand $c
	 * @param User $user
	 * @throws \Exception
	 * @return MaintenanceTask
	 */
	public function update(CreateMaintenanceTaskCommand $c, User $user): MaintenanceTask {
		self::check ( $c );
		$comment = self::plain ( $c->comment );

		// Nothing changed: it keeps saying who recorded it and when.
		if ($this->task === $c->task && ( float ) $this->cost === ( float ) $c->cost && self::plain ( $this->comment ) === $comment)
			return $this;

		$this->task = $c->task;
		$this->comment = $comment;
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
	 * @return Task|null null for a job in words of its own
	 */
	public function getTask(): ?Task{
		return $this->task;
	}
	
	/**
	 * What was done: the task in the given language, or the words it was written down in.
	 *
	 * @param string|null $locale
	 * @return string
	 */
	public function getDescription(?string $locale = null): string
	{
	    return $this->task === null ? $this->getComment () : $this->task->getLocalizedName($locale);
	}

	/**
	 * What else there is to say about the task. A job in words of its own has said it all.
	 *
	 * @return string
	 */
	public function getNote(): string
	{
		return $this->task === null ? '' : $this->getComment ();
	}
	
	/**
	 *
	 * @return float
	 */
	public function getCost(): float {
		return $this->cost;
	}	

	/**
	 * A note as it is kept: on one line, like the field it is typed in.
	 */
	public static function plain(?string $text): string {
		return trim ( ( string ) preg_replace ( '/\s+/u', ' ', ( string ) $text ) );
	}

	private static function check(CreateMaintenanceTaskCommand $c): void {
		if ($c->task === null && self::plain ( $c->comment ) === '')
			throw new \InvalidArgumentException ( "A maintenance task needs a task, or words for what was done." );
		if ($c->cost !== null && (! is_numeric ( $c->cost ) || ! ($c->cost >= 0)))
			throw new \InvalidArgumentException ( "Task cost can't be negative." );
	}
}
