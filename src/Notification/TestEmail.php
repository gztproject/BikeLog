<?php

namespace App\Notification;

use App\Entity\User\User;

/**
 * Sends the test email, and says why when it does not leave.
 */
final class TestEmail
{
    public function __construct(
        private readonly NotificationMailer $mailer,
        private readonly MailAttempt $attempt,
    ) {
    }

    /**
     * @return MailFailure|null null when the mail server took it, which does not yet mean that it was delivered
     */
    public function sendTo(User $user): ?MailFailure
    {
        return $this->attempt->make(fn () => $this->mailer->sendTest($user), 'The test email could not be sent.');
    }
}
