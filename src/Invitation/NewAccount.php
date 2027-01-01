<?php

namespace App\Invitation;

/**
 * What somebody who was invited says about themselves. The address is the one that was invited.
 */
final class NewAccount
{
    public ?string $username = null;
    public ?string $firstName = null;
    public ?string $lastName = null;
    public ?string $password = null;
}
