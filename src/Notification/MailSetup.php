<?php

namespace App\Notification;

use Symfony\Component\Mime\Address;

/**
 * Whether this server can send email at all, and who the emails come from.
 */
class MailSetup
{
    public function __construct(private readonly string $dsn, private readonly string $from)
    {
    }

    /**
     * False while MAILER_DSN is the "null" transport the application ships
     * with, which accepts every message and delivers none.
     */
    public function isConfigured(): bool
    {
        $dsn = strtolower(trim($this->dsn));

        return $dsn !== '' && ! str_starts_with($dsn, 'null:');
    }

    public function from(): Address
    {
        return Address::create($this->from);
    }
}
