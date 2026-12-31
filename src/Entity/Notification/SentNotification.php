<?php

namespace App\Entity\Notification;

use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/**
 * One thing a user was told about by email, so that the daily run tells them
 * once: a due item in one state of one cycle, or the overview of one month or
 * year.
 *
 * @ORM\Entity(repositoryClass="App\Repository\Notification\SentNotificationRepository")
 * @ORM\Table(name="sent_notification", uniqueConstraints={@ORM\UniqueConstraint(name="UNIQ_SENT_NOTIFICATION", columns={"user_id", "kind", "reference"})})
 */
class SentNotification
{
    public const KIND_DUE = 'due';

    public const KIND_MONTHLY = 'monthly';

    public const KIND_YEARLY = 'yearly';

    public const KINDS = [self::KIND_DUE, self::KIND_MONTHLY, self::KIND_YEARLY];

    public const MAX_REFERENCE = 191;

    /**
     *
     * @ORM\Id()
     * @ORM\Column(type="uuid")
     */
    private $id;

    /**
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\User\User")
     * @ORM\JoinColumn(nullable=false, onDelete="CASCADE")
     */
    private $user;

    /**
     *
     * @ORM\Column(type="string", length=16)
     */
    private $kind;

    /**
     * What it was about: for a due item its subject, cycle and state, for an
     * overview the month or year.
     *
     * @ORM\Column(type="string", length=191)
     */
    private $reference;

    /**
     *
     * @ORM\Column(type="datetime_immutable")
     */
    private $sentOn;

    public function __construct(User $user, string $kind, string $reference, ?DateTimeImmutable $sentOn = null)
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a kind of notification.', $kind));
        }
        if ($reference === '' || strlen($reference) > self::MAX_REFERENCE) {
            throw new \InvalidArgumentException('The reference of a notification is 1 to 191 characters long.');
        }

        $this->id = Uuid::uuid6();
        $this->user = $user;
        $this->kind = $kind;
        $this->reference = $reference;
        $this->sentOn = $sentOn ?? new DateTimeImmutable();
    }

    public function getId(): UuidInterface
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getReference(): string
    {
        return $this->reference;
    }

    public function getSentOn(): DateTimeImmutable
    {
        return $this->sentOn;
    }
}
