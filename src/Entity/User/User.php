<?php

namespace App\Entity\User;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use App\Entity\Base\AggregateBase;
use App\Entity\Workshop\CreateWorkshopCommand;
use App\Entity\Workshop\Workshop;
use App\Entity\Bike\CreateBikeCommand;
use App\Entity\Bike\Bike;
use App\Entity\Model\CreateModelCommand;
use App\Entity\Model\Model;
use App\Entity\Manufacturer\CreateManufacturerCommand;
use App\Entity\Manufacturer\Manufacturer;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Refueling\Refueling;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\Maintenance\Maintenance;
use App\Entity\MaintenanceTask\CreateMaintenanceTaskCommand;
use App\Entity\MaintenanceTask\MaintenanceTask;
use App\Entity\Task\CreateTaskCommand;
use App\Entity\Task\Task;
use App\Entity\Component\CreateComponentCommand;
use App\Entity\Component\Component;

/**
 *
 * @ORM\Table(name="app_users", uniqueConstraints={@ORM\UniqueConstraint(name="UNIQ_APP_USERS_USERNAME", columns={"username"})})
 * @ORM\Entity(repositoryClass="App\Repository\User\UserRepository")
 */
class User extends AggregateBase implements UserInterface, PasswordAuthenticatedUserInterface {
	public const MIN_PASSWORD_LENGTH = 8;

	/**
	 *
	 * @ORM\Column(type="string", length=255)
	 */
	private $username;

	/**
	 *
	 * @ORM\Column(type="string", length=255)
	 */
	private $firstName;

	/**
	 *
	 * @ORM\Column(type="string", length=255)
	 */
	private $lastName;

	/**
	 *
	 * @ORM\Column(type="string", length=255)
	 */
	private $password;

	/**
	 *
	 * @ORM\Column(type="array")
	 */
	private $roles;

	/**
	 *
	 * @ORM\Column(type="string", length=255)
	 */
	#[Assert\NotBlank]
	#[Assert\Email]
	private $email;

	/**
	 *
	 * @ORM\Column(type="string", length=20, nullable=true)
	 * @ORM\JoinColumn(nullable=true)
	 */
	private $mobile;

	/**
	 *
	 * @ORM\Column(type="boolean")
	 */
	private $isActive;

	/**
	 *
	 * @ORM\OneToMany(targetEntity="App\Entity\Workshop\Workshop", mappedBy="owner")
	 */
	private $ownedWorkshops;

	/**
	 *
	 * @ORM\OneToMany(targetEntity="App\Entity\Bike\Bike", mappedBy="owner")
	 */
	private $bikes;

	/**
	 *
	 * @ORM\ManyToMany(targetEntity="App\Entity\Workshop\Workshop", mappedBy="clients")
	 */
	private $workshops;

	/**
	 *
	 * @ORM\Column(type="string")
	 */
	private $profilePictureFilename;
	
	

	public const LOCALES = ['en', 'sl'];

	/**
	 * Email when something on a vehicle becomes due soon or overdue.
	 *
	 * @ORM\Column(type="boolean", options={"default": false})
	 */
	private $emailReminders = false;

	/**
	 * Email at the start of a month about the month before.
	 *
	 * @ORM\Column(type="boolean", options={"default": false})
	 */
	private $emailMonthlyOverview = false;

	/**
	 * Email in January about the year before.
	 *
	 * @ORM\Column(type="boolean", options={"default": false})
	 */
	private $emailYearlyOverview = false;

	/**
	 * The language emails are written in; the application's default when not chosen.
	 *
	 * @ORM\Column(type="string", length=5, nullable=true)
	 */
	private $locale;

	/**
	 *
	 * @param CreateUserCommand $c
	 * @param User $user
	 * @param UserPasswordEncoderInterface $passwordEncoder
	 * @return \App\Entity\User\User
	 */
	public function __construct(CreateUserCommand $c, ?User $user, UserPasswordHasherInterface $passwordHasher) {
		// Without anybody who made it, an account counts as made by itself.
		parent::__construct ( $user ?? $this );

		$this->username = $c->username;
		$this->firstName = $c->firstName;
		$this->lastName = $c->lastName;
		$this->email = $c->email;
		$this->mobile = $c->mobile;

		$this->isActive = true;

		$this->checkPasswordRequirements ( $c->password );
		$this->password = $passwordHasher->hashPassword ( $this, $c->password );

		$this->roles = array (
				$c->isRoleAdmin ? 'ROLE_ADMIN' : 'ROLE_USER'
		);

		$this->bikes = new ArrayCollection ();
		$this->workshops = new ArrayCollection ();
		$this->ownedWorkshops = new ArrayCollection ();

		$this->profilePictureFilename = $c->profilePictureFilename ?? "";

		return $this;
	}
	
	/**
	 * An account made on the server and not by somebody who is signed in, such as the first one of an install.
	 */
	public static function madeByItself(CreateUserCommand $c, UserPasswordHasherInterface $passwordHasher): User {
		return new User ( $c, null, $passwordHasher );
	}

	public function update(UpdateUserCommand $c, User $user, UserPasswordHasherInterface $passwordHasher) {
		$usernameChanged = $c->username !== null && $c->username !== '' && $c->username !== $this->username;
		$passwordChanged = strlen ( ( string ) $c->password ) != 0;

		// Admins may rename other accounts; everyone else has to confirm the account's current password.
		$isAdminEditingOther = $user->isAdmin () && ! $user->getId ()->equals ( $this->getId () );
		if ($usernameChanged && ! $isAdminEditingOther && ! $passwordHasher->isPasswordValid ( $this, ( string ) $c->oldPassword ))
			throw new \Exception ( "The current password is required to change the username." );

		if ($passwordChanged) {
			$this->checkPasswordRequirements ( $c->password );
			if (! $passwordHasher->isPasswordValid ( $this, ( string ) $c->oldPassword ))
				throw new \Exception ( "Old password is incorrect." );
		}

		parent::updateBase ( $user );
		if ($usernameChanged)
			$this->username = $c->username;
		if ($c->email != null && $c->email != $this->email)
			$this->email = $c->email;
		if ($c->firstName != null && $c->firstName != $this->firstName)
			$this->firstName = $c->firstName;
		if ($c->lastName != null && $c->lastName != $this->lastName)
			$this->lastName = $c->lastName;
		if ($c->mobile != null && $c->mobile != $this->mobile)
			$this->mobile = $c->mobile;
		if ($c->profilePictureFilename != null && $c->profilePictureFilename != $this->profilePictureFilename)
			$this->profilePictureFilename = $c->profilePictureFilename;

		if ($passwordChanged)
			$this->password = $passwordHasher->hashPassword ( $this, $c->password );
	}
	/**
	 * Somebody who does not know the old password chooses a new one. Whoever calls this made sure that it is them.
	 */
	public function choosePassword(#[\SensitiveParameter] string $password, UserPasswordHasherInterface $passwordHasher): void {
		$this->checkPasswordRequirements ( $password );
		parent::updateBase ( $this );
		$this->password = $passwordHasher->hashPassword ( $this, $password );
	}
	private function checkPasswordRequirements(string $password) {
		$passwordMustHaveNumbers = false;
		$passwordMustHaveSpecials = false;

		// Count characters, not bytes, so multibyte input cannot satisfy the minimum with fewer characters.
		if (mb_strlen ( $password, 'UTF-8' ) < self::MIN_PASSWORD_LENGTH)
			throw new \Exception ( "The password must be at least " . self::MIN_PASSWORD_LENGTH . " characters long." );

		if ($passwordMustHaveNumbers && preg_match ( '/\\d/', $password ) === 0)
			throw new \Exception ( "The password must contain at least one number." );

		if ($passwordMustHaveSpecials && preg_match ( '/[\'\/~`\!@#\$%\^&\*\(\)_\-\+=\{\}\[\]\|;:"\<\>,\.\?\\\]/', $password ) === 0)
			throw new \Exception ( "The password must contain at least one special character." );
	}

	/**
	 *
	 * @param object $to
	 * @return object
	 */
	public function mapTo(object $to): object {
		if ($to instanceof UpdateUserCommand) {
			$reflect = new \ReflectionClass ( $this );
			$props = $reflect->getProperties ();
			foreach ( $props as $prop ) {
				$name = $prop->getName ();
				if (property_exists ( $to, $name )) {
					$to->$name = $this->$name;
				}
			}
			$to->isRoleAdmin = $this->isAdmin();
			$to->password = "";
		} else {
			throw (new \Exception ( 'Can\'t map ' . get_class ( $this ) . ' to ' . get_class ( $to ) ));
		}
		return $to;
	}

	/*
	 * *****************************************************************
	 * Entity creators (everything should be created by a user)
	 * *****************************************************************
	 */

	/**
	 * Creates a new User.
	 *
	 * @param CreateUserCommand $c
	 * @param UserPasswordEncoderInterface $passwordEncoder
	 * @return User New user
	 */
	public function createUser(CreateUserCommand $c, UserPasswordHasherInterface $passwordHasher): User {
	    return new User ( $c, $this, $passwordHasher );
	}

	/**
	 *
	 * @param CreateWorkshopCommand $c
	 * @return Workshop
	 */
	public function createWorkshop(CreateWorkshopCommand $c): Workshop {
		$workshop = new Workshop ( $c, $this );
		$this->ownedWorkshops->add ( $workshop );
		return $workshop;
	}

	/**
	 *
	 * @param CreateBikeCommand $c
	 * @return Bike
	 */
	public function createBike(CreateBikeCommand $c): Bike {
		$bike = new Bike ( $c, $this );
		$this->bikes->add ( $bike );
		return $bike;
	}

	/**
	 *
	 * @param CreateManufacturerCommand $c
	 * @return Manufacturer
	 */
	public function createManufacturer(CreateManufacturerCommand $c): Manufacturer {
		return new Manufacturer ( $c, $this );
	}

	/**
	 *
	 * @param CreateComponentCommand $c
	 * @return Component
	 */
	public function createComponent(CreateComponentCommand $c): Component {
		return new Component ( $c, $this );
	}

	/**
	 *
	 * @param CreateTaskCommand $c
	 * @return Task
	 */
	public function createTask(CreateTaskCommand $c): Task {
		return new Task ( $c, $this );
	}

	/*
	 * ***************************************************************
	 * Getters (Needed by Symfony)
	 * ***************************************************************
	 */
	public function getUsername(): ?string {
		return $this->username;
	}
	public function getFirstName(): ?string {
		return $this->firstName;
	}
	public function getLastName(): ?string {
		return $this->lastName;
	}
	public function getFullname(): ?string {
		return $this->firstName . " " . $this->lastName;
	}
	public function getPlainPassword(): ?string {
		return null;
	}
	public function getPassword(): ?string {
		return $this->password;
	}
	public function getEmail(): ?string {
		return $this->email;
	}
	/**
	 * What the user wants to get by email, and in which language.
	 *
	 * @param bool $reminders
	 * @param bool $monthlyOverview
	 * @param bool $yearlyOverview
	 * @param string|null $locale one of LOCALES, or null for the application's default
	 * @param User $user who changes it
	 */
	public function changeEmailSettings(bool $reminders, bool $monthlyOverview, bool $yearlyOverview, ?string $locale, User $user): void {
		if ($locale !== null && ! in_array ( $locale, self::LOCALES, true ))
			throw new \InvalidArgumentException ( 'Emails are written in English or Slovenian.' );

		parent::updateBase ( $user );
		$this->emailReminders = $reminders;
		$this->emailMonthlyOverview = $monthlyOverview;
		$this->emailYearlyOverview = $yearlyOverview;
		$this->locale = $locale;
	}
	/**
	 * Deleting a user: the account is switched off and everything it
	 * recorded stays. The vehicles, the history and the rows this user
	 * created all point at the account, so the row itself has to stay.
	 *
	 * @param User $user who deletes it
	 */
	public function deactivate(User $user): void {
		parent::updateBase ( $user );
		$this->isActive = false;
		$this->emailReminders = false;
		$this->emailMonthlyOverview = false;
		$this->emailYearlyOverview = false;
	}
	/**
	 * Undoes deactivate(). The email choices stay off: the user switches
	 * them on again.
	 *
	 * @param User $user who restores it
	 */
	public function restore(User $user): void {
		parent::updateBase ( $user );
		$this->isActive = true;
	}
	public function wantsEmailReminders(): bool {
		return ( bool ) $this->emailReminders;
	}
	public function wantsMonthlyOverview(): bool {
		return ( bool ) $this->emailMonthlyOverview;
	}
	public function wantsYearlyOverview(): bool {
		return ( bool ) $this->emailYearlyOverview;
	}
	public function wantsAnyEmail(): bool {
		return $this->wantsEmailReminders () || $this->wantsMonthlyOverview () || $this->wantsYearlyOverview ();
	}
	public function getLocale(): ?string {
		return $this->locale;
	}
	public function getMobile(): ?string {
		return $this->mobile;
	}
	public function getIsActive(): ?bool {
		return $this->isActive;
	}
	public function getRoles(): array {
		if ($this->roles == null)
			return array (
					'ROLE_USER'
			);
		return $this->roles;
	}
	public function isEnabled(): bool {
		return $this->isActive;
	}
	public function isAdmin(): bool {
		return in_array ( 'ROLE_ADMIN', $this->getRoles () );
	}
	public function __toString(): string {
		return $this->username . ": " . $this->getFullname ();
	}
	public function getBikes(): Collection {
		return $this->bikes;
	}
	public function getWorkshops(): Collection {
		return $this->workshops;
	}
	public function getOwnedWorkshops(): Collection {
		return $this->ownedWorkshops;
	}

	/**
	 *
	 * @return string
	 */
	public function getProfilePictureFilename(): string {
		if (! $this->hasProfilePicture ())
			return "img/user.png";
		return "uploads/users/" . $this->profilePictureFilename;
	}

	/**
	 *
	 * @return bool
	 */
	public function hasProfilePicture(): bool {
		return trim ( $this->profilePictureFilename ) != "";
	}

	/*
	 * ********************************************************************
	 * Stuff needed by UserInterface
	 * ********************************************************************
	 */
	
	public function eraseCredentials(): void {
	}
	public function getSalt(): ?string {
		return null;
	}
	/**
	 * Returns the identifier for this user (e.g. its username or email address).
	 */
	public function getUserIdentifier(): string
	{
	    return $this->username;
	}
}
