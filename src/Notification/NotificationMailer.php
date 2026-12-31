<?php

namespace App\Notification;

use App\Catalogue\LocalizedCatalogue;
use App\Due\DueItem;
use App\Entity\Notification\SentNotification;
use App\Entity\User\User;
use DateTimeImmutable;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Writes and sends the emails, each in the language its reader chose.
 */
class NotificationMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly MailSetup $setup,
        private readonly LocaleSwitcher $localeSwitcher,
        private readonly TranslatorInterface $translator,
        private readonly LocalizedCatalogue $catalogue,
        private readonly string $defaultLocale,
    ) {
    }

    public function localeFor(User $user): string
    {
        return $user->getLocale() ?? $this->defaultLocale;
    }

    /**
     * What became due soon or overdue.
     *
     * @param DueItem[] $items
     */
    public function sendDue(User $user, array $items, DateTimeImmutable $today): void
    {
        $items = array_values($items);
        if ($items === []) {
            return;
        }

        $this->send($user, function (string $locale) use ($items, $today): TemplatedEmail {
            if (count($items) === 1) {
                $subject = $this->translator->trans('mail.due.subjectOne', [
                    '%title%' => $this->title($items[0]),
                    '%vehicle%' => $items[0]->bike->getName(),
                    '%status%' => $this->translator->trans('status.'.$items[0]->status),
                ]);
            } else {
                $subject = $this->translator->trans('mail.due.subjectMany', ['%count%' => count($items)]);
            }

            return (new TemplatedEmail())
                ->subject($subject)
                ->htmlTemplate('mail/due.html.twig')
                ->textTemplate('mail/due.txt.twig')
                ->context(['items' => $items, 'today' => $today, 'locale' => $locale]);
        });
    }

    /**
     * A month or a year in figures.
     *
     * @param string $kind SentNotification::KIND_MONTHLY or KIND_YEARLY
     * @param DueItem[] $attention what is overdue or due soon now
     * @param DueItem[] $comingUp what comes next
     */
    public function sendOverview(User $user, Overview $overview, string $kind, array $attention, array $comingUp, DateTimeImmutable $today): void
    {
        $this->send($user, function (string $locale) use ($overview, $kind, $attention, $comingUp, $today): TemplatedEmail {
            $yearly = $kind === SentNotification::KIND_YEARLY;
            $period = $yearly ? $overview->from->format('Y') : self::monthName($overview->from, $locale);

            return (new TemplatedEmail())
                ->subject($this->translator->trans($yearly ? 'mail.overview.subjectYear' : 'mail.overview.subjectMonth', ['%period%' => $period]))
                ->htmlTemplate('mail/overview.html.twig')
                ->textTemplate('mail/overview.txt.twig')
                ->context([
                    'overview' => $overview,
                    'yearly' => $yearly,
                    'period' => $period,
                    'attention' => array_values($attention),
                    'comingUp' => array_values($comingUp),
                    'today' => $today,
                    'locale' => $locale,
                ]);
        });
    }

    /**
     * A message that only shows that email from this server arrives.
     */
    public function sendTest(User $user): void
    {
        $this->send($user, fn (string $locale): TemplatedEmail => (new TemplatedEmail())
            ->subject($this->translator->trans('mail.test.subject'))
            ->htmlTemplate('mail/test.html.twig')
            ->textTemplate('mail/test.txt.twig')
            ->context(['locale' => $locale]));
    }

    /**
     * "November 2026", in the reader's language.
     */
    public static function monthName(DateTimeImmutable $month, string $locale): string
    {
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $month->getTimezone(), null, 'LLLL y');

        return (string) $formatter->format($month);
    }

    private function title(DueItem $item): string
    {
        return $item->isReminder() ? $item->reminder->getTitle() : $this->catalogue->name($item->task);
    }

    /**
     *
     * @param callable(string): TemplatedEmail $write gets the reader's language, which is also the current one while it runs
     */
    private function send(User $user, callable $write): void
    {
        $locale = $this->localeFor($user);

        // The email is rendered while it is sent, so both happen in the reader's language.
        $this->localeSwitcher->runWithLocale($locale, function () use ($user, $write, $locale): void {
            $email = $write($locale)
                ->from($this->setup->from())
                ->to(new Address((string) $user->getEmail(), (string) $user->getFullname()));

            $this->mailer->send($email);
        });
    }
}
