<?php

namespace App\Password;

use App\Entity\User\User;
use App\Notification\MailAttempt;
use App\Notification\MailSetup;
use App\Notification\ServerLinks;
use App\Repository\User\UserRepository;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Answers those who forgot their password with an email.
 *
 * Nobody may find out here who has an account. The page therefore always says
 * the same, and accounts are only looked for once it is on its way: otherwise
 * the time it takes to send an email would tell.
 */
final class ForgottenPasswords
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordLinks $links,
        private readonly PasswordMailer $mailer,
        private readonly MailAttempt $attempt,
        private readonly MailSetup $mailSetup,
        private readonly ServerLinks $serverLinks,
        private readonly RateLimiterFactoryInterface $passwordAccountLimiter,
        private readonly EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * Whether this server can send an email with a link that can be trusted.
     */
    public function canBeAnswered(): bool
    {
        return $this->mailSetup->isConfigured() && $this->serverLinks->areSafeForStrangers();
    }

    /**
     * @param string $who    a username or an address
     * @param string $locale the language of the page, for those who did not choose one for their emails
     */
    public function ask(string $who, string $locale): void
    {
        // Listens only once somebody asked, so that no other page has to load what it takes to send an email.
        $afterwards = function () use (&$afterwards, $who, $locale): void {
            $this->dispatcher->removeListener(KernelEvents::TERMINATE, $afterwards);
            $this->answer($who, $locale);
        };
        $this->dispatcher->addListener(KernelEvents::TERMINATE, $afterwards);
    }

    private function answer(string $who, string $locale): void
    {
        foreach ($this->byAddress($this->users->knownAs($who)) as $address => $accounts) {
            $language = $accounts[0]->getLocale() ?? $locale;
            $links = array_map(fn (User $user): PasswordLink => $this->links->make($user, PasswordLink::AN_HOUR, $language), $accounts);
            $this->attempt->make(
                fn () => $this->mailer->send((string) $address, $links, $language),
                'The link for a forgotten password could not be sent.'
            );
        }
    }

    /**
     * By the address as the account has it, never as somebody typed it: two that look the same can be two people.
     * Without those who were sent enough already: a stranger can ask as well.
     *
     * @param User[] $accounts
     *
     * @return array<string, non-empty-list<User>>
     */
    private function byAddress(array $accounts): array
    {
        $byAddress = [];
        foreach ($accounts as $account) {
            if ($this->passwordAccountLimiter->create((string) $account->getId())->consume()->isAccepted()) {
                $byAddress[(string) $account->getEmail()][] = $account;
            }
        }

        return $byAddress;
    }
}
