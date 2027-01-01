<?php

namespace App\Password;

/**
 * Leads to the page where one user chooses a new password.
 */
final class PasswordLink
{
    /** For one who forgot it and waits for the email. */
    public const AN_HOUR = '+1 hour';

    /** For one who does not know of it yet: an administrator made it. */
    public const A_DAY = '+1 day';

    public function __construct(
        public readonly string $username,
        public readonly string $url,
    ) {
    }
}
