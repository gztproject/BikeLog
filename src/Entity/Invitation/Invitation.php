<?php

namespace App\Entity\Invitation;

use App\Entity\Base\AggregateBase;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * An email that invites one person: to share vehicles with a workshop, or
 * just to BikeLog. It is here for as long as it waits for an answer. Once it
 * is used or withdrawn, it is gone.
 *
 * The link in the email ends with a code. Only its hash is kept, so nobody
 * can make an account from what is in the database or in a backup of it.
 *
 * @ORM\Entity(repositoryClass="App\Repository\Invitation\InvitationRepository")
 * @ORM\Table(name="invitation", uniqueConstraints={@ORM\UniqueConstraint(name="uniq_invitation_code", columns={"code_hash"})})
 */
class Invitation extends AggregateBase
{
    public const VALID_FOR = '+14 days';

    /**
     * @ORM\Column(type="string", length=255)
     */
    private $email;

    /**
     * The workshop that invites. None: an administrator invites to BikeLog.
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Workshop\Workshop")
     * @ORM\JoinColumn(nullable=true, onDelete="CASCADE")
     */
    private $workshop;

    /**
     * @ORM\Column(type="string", length=64)
     */
    private $codeHash;

    /**
     * The language the email was written in.
     *
     * @ORM\Column(type="string", length=5)
     */
    private $locale;

    /**
     * @ORM\Column(type="datetime_immutable")
     */
    private $expiresOn;

    public function __construct(User $sender, string $email, ?Workshop $workshop, string $code, string $locale)
    {
        parent::__construct($sender);
        $this->email = $email;
        $this->workshop = $workshop;
        if (! $this->isManagedBy($sender)) {
            throw new \LogicException('A workshop invites through its owner, BikeLog through an administrator.');
        }
        $this->sentAs($code, $locale);
    }

    public static function newCode(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hash(string $code): string
    {
        return hash('sha256', $code);
    }

    /**
     * It was sent once more. The link from before stops working.
     */
    public function sentAgain(User $sender, string $code, string $locale): void
    {
        parent::updateBase($sender);
        $this->sentAs($code, $locale);
    }

    /**
     * Who may send it again or withdraw it.
     */
    public function isManagedBy(User $user): bool
    {
        return $this->workshop === null ? $user->isAdmin() : $this->workshop->isOwnedBy($user);
    }

    /**
     * Whether the link still works: it is not too old, and whoever sent it could still do so.
     */
    public function isOpen(): bool
    {
        return ! $this->isExpired() && $this->getSender()->isEnabled() && $this->isManagedBy($this->getSender());
    }

    public function isExpired(): bool
    {
        return $this->expiresOn <= new DateTimeImmutable();
    }

    public function getSender(): User
    {
        return $this->updatedBy ?? $this->createdBy;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getWorkshop(): ?Workshop
    {
        return $this->workshop;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getExpiresOn(): DateTimeImmutable
    {
        return $this->expiresOn;
    }

    private function sentAs(string $code, string $locale): void
    {
        $this->codeHash = self::hash($code);
        $this->locale = $locale;
        $this->expiresOn = new DateTimeImmutable(self::VALID_FOR);
    }
}
