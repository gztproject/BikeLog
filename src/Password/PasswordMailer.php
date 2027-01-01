<?php

namespace App\Password;

use App\Entity\User\User;
use App\Notification\MailSetup;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Writes and sends the email with the link to choose a new password.
 */
class PasswordMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly MailSetup $setup,
        private readonly LocaleSwitcher $localeSwitcher,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param non-empty-list<PasswordLink> $links  one for each account that has this address
     * @param User|null                    $sender the administrator who sends it, or null when it was asked for with the form
     */
    public function send(string $address, array $links, string $locale, ?User $sender = null): void
    {
        // The email is rendered while it is sent, so both happen in its language.
        $this->localeSwitcher->runWithLocale($locale, function () use ($address, $links, $locale, $sender): void {
            $this->mailer->send((new TemplatedEmail())
                ->from($this->setup->from())
                ->to($address)
                ->subject($this->translator->trans('mail.password.subject'))
                ->htmlTemplate('mail/password.html.twig')
                ->textTemplate('mail/password.txt.twig')
                ->context(['links' => $links, 'sender' => $sender?->getFullname(), 'locale' => $locale]));
        });
    }
}
