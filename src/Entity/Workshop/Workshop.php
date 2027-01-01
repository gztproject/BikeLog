<?php

namespace App\Entity\Workshop;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use App\Entity\Base\AggregateBase;
use App\Entity\User\User;

/**
 *
 * @ORM\Entity(repositoryClass="App\Repository\Workshop\WorkshopRepository")
 */
class Workshop extends AggregateBase {
	/**
	 *
	 * @ORM\Column(type="string", length=255)
	 */
	private $name;

	/**
	 *
	 * @ORM\ManyToOne(targetEntity="App\Entity\User\User", inversedBy="ownedWorkshops")
	 */
	private $owner;

	/**
	 *
	 * @ORM\ManyToMany(targetEntity="App\Entity\User\User", inversedBy="workshops")
	 */
	private $clients;
	
	/**
	 *
	 * @ORM\OneToMany(targetEntity="App\Entity\Maintenance\Maintenance", mappedBy="workshop")
	 */
	private $maintenances;

	/**
	 * The end of the address the workshop gives to riders, so that they can share a vehicle with it. None: it takes no new ones.
	 *
	 * @ORM\Column(type="string", length=64, nullable=true, unique=true)
	 */
	private $inviteCode;

	/**
	 *
	 * @param CreateWorkshopCommand $c
	 * @param User $user
	 * @throws \Exception
	 */
	public function __construct(CreateWorkshopCommand $c, User $user) {
		if ($user == null)
			throw new \Exception ( "Can't create entity without a user." );
		if ($c == null)
			throw new \Exception ( "Can't create entity without a command." );

		parent::__construct ( $user );
		$this->name = trim ( $c->name );
		$this->owner = $user;
		$this->clients = new ArrayCollection ();
	}

	/**
	 *
	 * @param UpdateWorkshopCommand $c
	 * @param User $user
	 * @throws \Exception
	 * @return Workshop
	 */
	public function update(UpdateWorkshopCommand $c, User $user): Workshop {
		$this->name = trim ( $c->name );
		parent::updateBase ( $user );
		return $this;
	}
	
	/**
	 * 
	 * @param User $client
	 * @param User $user
	 * @return Workshop
	 */
	public function addClient(User $client, User $user): Workshop{
		if ($this->clients->contains($client))
			return $this;
		parent::updateBase($user);
		$this->clients->add($client);
		return $this;
	}

	/**
	 * @param User $client
	 * @param User $user
	 * @return Workshop
	 */
	public function removeClient(User $client, User $user): Workshop {
		if ($this->clients->removeElement ( $client ))
			parent::updateBase ( $user );
		return $this;
	}

	/**
	 * Gives out a new address for riders. The one from before stops working.
	 *
	 * @param User $user
	 */
	public function invite(User $user): void {
		$this->inviteCode = bin2hex ( random_bytes ( 16 ) );
		parent::updateBase ( $user );
	}

	/**
	 * Takes the address back. Vehicles that are shared already stay shared.
	 *
	 * @param User $user
	 */
	public function stopInviting(User $user): void {
		$this->inviteCode = null;
		parent::updateBase ( $user );
	}

	/*
	 * Getters
	 *
	 */
	public function getName(): string {
		return $this->name;
	}
	public function getOwner(): User {
		return $this->owner;
	}
	public function isOwnedBy(User $user): bool {
		return $this->owner->getId ()->equals ( $user->getId () );
	}

	public function getInviteCode(): ?string {
		return $this->inviteCode;
	}

	public function getClients(): Collection {
		return $this->clients;
	}
	public function hasClient(User $user): bool
	{
		foreach($this->clients as $c)
		{
			if($c == $user)
				return true;
		}
		return false;
	}
	public function getWorkTime(): float
	{
		$total = 0;
		foreach($this->maintenances as $m)
			$total += $m->getSpentTime();
		return $total;
	}
}
