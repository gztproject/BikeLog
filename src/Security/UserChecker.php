<?php

namespace App\Security;

use App\Entity\User\User;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Keeps deleted accounts out. Deleting a user switches the account off and
 * keeps everything they recorded, so the account still exists and its
 * password would still match.
 *
 * The sign-in page answers as for a wrong password: Symfony hides this
 * exception, so the page does not tell whether an account exists.
 */
final class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof User && ! $user->isEnabled()) {
            throw new DisabledException('This account is switched off.');
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
    }
}
