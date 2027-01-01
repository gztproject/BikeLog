<?php

namespace App\Invitation;

use App\Entity\Invitation\Invitation;
use App\Notification\MailSetup;
use App\Notification\ServerLinks;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Writes and sends the email with the link of an invitation.
 */
class InvitationMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly MailSetup $setup,
        private readonly LocaleSwitcher $localeSwitcher,
        private readonly TranslatorInterface $translator,
        private readonly ServerLinks $links,
    ) {
    }

    /**
     * @param string $code what the link ends with; the invitation itself only knows its hash
     */
    public function send(Invitation $invitation, string $code): void
    {
        $link = $this->links->to('invitation', ['code' => $code]);
        $sender = (string) $invitation->getSender()->getFullname();
        $workshop = $invitation->getWorkshop()?->getName();

        // The email is rendered while it is sent, so both happen in its language.
        $this->localeSwitcher->runWithLocale($invitation->getLocale(), function () use ($invitation, $link, $sender, $workshop): void {
            $this->mailer->send((new TemplatedEmail())
                ->from($this->setup->from())
                ->to($invitation->getEmail())
                ->subject($this->translator->trans('mail.invitation.subject', ['%from%' => $workshop ?? $sender]))
                ->htmlTemplate('mail/invitation.html.twig')
                ->textTemplate('mail/invitation.txt.twig')
                ->context([
                    'link' => $link,
                    'sender' => $sender,
                    'workshop' => $workshop,
                    'until' => $invitation->getExpiresOn(),
                    'locale' => $invitation->getLocale(),
                ]));
        });
    }
}
