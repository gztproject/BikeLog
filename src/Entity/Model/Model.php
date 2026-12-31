<?php

namespace App\Entity\Model;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use App\Entity\Base\AggregateBase;
use App\Entity\Manufacturer\Manufacturer;
use App\Entity\ServicePlan\PlanLine;
use App\Entity\ServicePlan\PlanLineCommand;
use App\Entity\User\User;
use App\Entity\Task\Task;

/**
 *
 * @ORM\Entity(repositoryClass="App\Repository\Model\ModelRepository")
 */
class Model extends AggregateBase {

	/**
	 *
	 * @ORM\Column(type="string", length=255)
	 */
	private $name;

	/**
	 *
	 * @ORM\Column(type="string", length=255)
	 */
	private $alterName;

	/**
	 *
	 * @ORM\Column(type="integer")
	 */
	private $displacement;

	/**
	 *
	 * @ORM\Column(type="integer")
	 */
	private $yearFrom;

	/**
	 *
	 * @ORM\Column(type="integer")
	 */
	private $yearTo;

	/**
	 *
	 * @ORM\ManyToOne(targetEntity="App\Entity\Manufacturer\Manufacturer", inversedBy="models")
	 */
	private $manufacturer;

	/**
	 *
	 * @ORM\OneToMany(targetEntity="App\Entity\ServicePlan\PlanLine", mappedBy="model")
	 */
	private $planLines;

	/**
	 *
	 * @ORM\Column(type="array")
	 */
	private $vinRanges;
	
	/**
	 *
	 * @ORM\Column(type="decimal", precision=5, scale=2)
	 */
	private $fuelTankSize;
	
	
	/**
	 *
	 * @ORM\Column(type="string")
	 */
	private $pictureFilename;


	/**
	 *
	 * @param CreateModelCommand $c
	 * @param User $user
	 * @throws \Exception
	 */
	public function __construct(CreateModelCommand $c, Manufacturer $manufacturer, User $user) {
		if ($user == null)
			throw new \Exception ( "Can't create entity without a user." );
		if ($c == null)
			throw new \Exception ( "Can't create entity without a command." );

		parent::__construct ( $user );

		$this->manufacturer = $manufacturer;
		$this->name = $c->name;
		$this->alterName = $c->alterName;
		$this->displacement = $c->displacement;
		$this->yearFrom = $c->yearFrom;
		$this->yearTo = $c->yearTo;
		$this->fuelTankSize = $c->fuelTankSize;

		$this->vinRanges = $c->vinRanges;

		$this->planLines = new ArrayCollection ();

		$this->pictureFilename = $c->pictureFilename ?? "";
	}

	/**
	 *
	 * @param UpdateModelCommand $c
	 * @param User $user
	 * @throws \Exception
	 * @return Model
	 */
	public function update(UpdateModelCommand $c, User $user): Model {
		throw new \Exception ( "Not implemented yet." );
		parent::updateBase ( $user );
		return $this;
	}

	/**
	 * Adds a line to the plan that every vehicle of this model starts with.
	 *
	 * @param PlanLineCommand $c
	 * @param User $user
	 * @return PlanLine
	 */
	public function createPlanLine(PlanLineCommand $c, User $user): PlanLine {
		if ($c->task instanceof Task && $this->getPlanLineFor ( $c->task ) !== null)
			throw new \Exception ( "This model's plan already has that task." );

		$line = new PlanLine ( $c, $this, $user );
		$this->planLines->add ( $line );
		return $line;
	}

	/**
	 * Takes a line out of the plan. The caller removes it from the database.
	 *
	 * @param PlanLine $line
	 */
	public function removePlanLine(PlanLine $line): void {
		$this->planLines->removeElement ( $line );
	}

	/*
	 * =================================================
	 * Getters
	 * =================================================
	 */

	/**
	 *
	 * @return string
	 */
	public function getName(): string {
		return $this->name;
	}

	/**
	 *
	 * @return string
	 */
	public function getAlterName(): string {
		return $this->alterName;
	}

	/**
	 *
	 * @return Manufacturer
	 */
	public function getManufacturer(): Manufacturer {
		return $this->manufacturer;
	}

	/**
	 *
	 * @return array
	 */
	public function getVinRanges(): array {
		return $this->vinRanges;
	}

	/**
	 *
	 * @return int
	 */
	public function getYearFrom(): int {
		return $this->yearFrom;
	}

	/**
	 *
	 * @return int
	 */
	public function getYearTo(): int {
		return $this->yearTo;
	}

	/**
	 *
	 * @return int
	 */
	public function getDisplacement(): int {
		return $this->displacement;
	}

	/**
	 * The plan every vehicle of this model starts with.
	 *
	 * @return Collection
	 */
	public function getPlanLines(): Collection {
		return $this->planLines;
	}

	/**
	 *
	 * @param Task $task
	 * @return PlanLine|NULL
	 */
	public function getPlanLineFor(Task $task): ?PlanLine {
		foreach ( $this->planLines as $line ) {
			if ($line->getTask ()->getId ()->equals ( $task->getId () ))
				return $line;
		}
		return null;
	}

	/**
	 *
	 * @return bool
	 */
	public function hasPicture(): bool {
		return trim ( ( string ) $this->pictureFilename ) !== "";
	}

	/**
	 *
	 * @return string
	 */
	public function getPictureFilename(): string {
		if (trim ( $this->pictureFilename ) == "")
			return "img/No_motorcycle.png";
		return "uploads/models/" . $this->pictureFilename;
	}
	
	/**
	 * 
	 * @return float
	 */
	public function getFuelTankSize(): float{
		return (float) $this->fuelTankSize;
	}
	
	/**
	 * 
	 * @return String
	 */
	public function __toString():String{
		return $this->getManufacturer()->getName() . " " . $this->getName();
	}
}
