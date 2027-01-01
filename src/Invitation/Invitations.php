<?php

namespace App\Invitation;

use App\Entity\Invitation\Invitation;
use App\Entity\User\CreateUserCommand;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use App\Notification\MailAttempt;
use App\Notification\MailFailure;
use App\Repository\Invitation\InvitationRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Invitations by email: sent, sent again, withdrawn and used.
 *
 * Each is for one person and works once. Whoever has no account makes one
 * with it, always as an ordinary user.
 */
final class Invitations
{
    /** How long after it expired an invitation can still be seen and sent again. */
    private const KEPT = '-30 days';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly InvitationRepository $invitations,
        private readonly InvitationMailer $mailer,
        private readonly MailAttempt $attempt,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    /**
     * Invites an address. One that is invited already gets a new link in place of the old one.
     *
     * @param Workshop|null $workshop null to invite to BikeLog
     * @param string        $locale   the language of the email
     *
     * @return MailFailure|null null when the mail server took it; otherwise everything is as it was before
     */
    public function send(User $sender, string $email, ?Workshop $workshop, string $locale): ?MailFailure
    {
        $this->invitations->forgetExpiredBefore(new DateTimeImmutable(self::KEPT));

        $invitation = $this->invitations->waitingFor($email, $workshop);
        $code = Invitation::newCode();
        if ($invitation === null) {
            $invitation = new Invitation($sender, $email, $workshop, $code, $locale);
        } else {
            $invitation->sentAgain($sender, $code, $locale);
        }

        $failure = $this->attempt->make(fn () => $this->mailer->send($invitation, $code), 'An invitation could not be sent.');
        if ($failure === null) {
            $this->entityManager->persist($invitation);
            $this->entityManager->flush();
        } elseif ($this->entityManager->contains($invitation)) {
            // The link from before still works.
            $this->entityManager->refresh($invitation);
        }

        return $failure;
    }

    public function withdraw(Invitation $invitation): void
    {
        $this->invitations->take($invitation);
    }

    /**
     * The invitation behind a link, as long as the link works.
     */
    public function open(string $code): ?Invitation
    {
        $invitation = $this->invitations->withCode($code);

        return $invitation?->isOpen() ? $invitation : null;
    }

    /**
     * Makes an account for the address that was invited. A client of a workshop finds it on their list from then on;
     * nothing is shared with it yet.
     *
     * @return User|null null when the invitation was used or withdrawn in the meantime
     */
    public function createAccount(Invitation $invitation, NewAccount $account): ?User
    {
        return $this->entityManager->wrapInTransaction(function () use ($invitation, $account): ?User {
            if (! $this->invitations->take($invitation)) {
                return null;
            }

            $command = new CreateUserCommand();
            $command->username = $account->username;
            $command->firstName = $account->firstName;
            $command->lastName = $account->lastName;
            $command->password = $account->password;
            $command->email = $invitation->getEmail();
            $command->isRoleAdmin = false;
            $user = $invitation->getSender()->createUser($command, $this->passwordHasher);
            $this->entityManager->persist($user);
            $invitation->getWorkshop()?->addClient($user, $user);

            return $user;
        });
    }
}
