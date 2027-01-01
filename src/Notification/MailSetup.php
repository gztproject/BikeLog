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

    /**
     * The same text without the username, password or key from MAILER_DSN. Mail servers and PHP repeat some of it in
     * what they report.
     */
    public function withoutSecrets(string $text): string
    {
        $secrets = [$this->dsn];
        // There can be more than one: failover(smtp://… smtp://…).
        preg_match_all('~//([^:@/\s]*)(?::([^@/\s]*))?@~', $this->dsn, $parts);
        foreach ([...$parts[1], ...$parts[2]] as $part) {
            $plain = rawurldecode($part);
            array_push($secrets, $part, $plain, base64_encode($plain));
        }
        $secrets = array_filter($secrets, static fn (string $secret): bool => trim($secret) !== '');
        // The longest first, or a short one would leave a part of it.
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return str_replace($secrets, '…', $text);
    }

    public function from(): Address
    {
        return Address::create($this->from);
    }
}
