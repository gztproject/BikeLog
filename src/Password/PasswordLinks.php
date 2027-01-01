<?php

namespace App\Password;

use App\Entity\User\User;
use App\Notification\ServerLinks;
use App\Repository\User\UserRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Makes links to choose a new password, and tells whether one still works.
 *
 * Nothing about them is recorded. A link is signed with the secret of the
 * server, and what is signed includes the password it replaces (its hash). So
 * it works once, and all links of a user stop working as soon as the password,
 * the username or the address is another one.
 */
final class PasswordLinks
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly ServerLinks $links,
        #[Autowire('%kernel.secret%')] #[\SensitiveParameter] private readonly string $secret,
    ) {
        if ($secret === '') {
            throw new \InvalidArgumentException('A non-empty secret is required.');
        }
    }

    /**
     * @param string $validFor PasswordLink::AN_HOUR or PasswordLink::A_DAY
     * @param string $language of whoever gets it, for a browser that does not know it yet
     */
    public function make(User $user, string $validFor, string $language): PasswordLink
    {
        $until = (new \DateTimeImmutable($validFor))->getTimestamp();

        return new PasswordLink((string) $user->getUsername(), $this->links->to('password_choose', [
            'id' => (string) $user->getId(),
            'until' => $until,
            'signature' => $this->sign($user, $until),
            'language' => $language,
        ]));
    }

    /**
     * Whose link it is, or null when it does not work, for whatever reason.
     */
    public function open(string $id, int $until, string $signature): ?User
    {
        $user = $until > time() ? $this->users->find(strtolower($id)) : null;

        return $user !== null && $user->isEnabled() && hash_equals($this->sign($user, $until), $signature) ? $user : null;
    }

    private function sign(User $user, int $until): string
    {
        // What it is for comes first: the cookie that keeps somebody signed in is signed with the same secret.
        $signed = ['password-link', (string) $user->getId(), $until, $user->getUsername(), $user->getEmail(), $user->getPassword()];

        return hash_hmac('sha256', json_encode($signed, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $this->secret);
    }
}
