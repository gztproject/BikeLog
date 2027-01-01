<?php

namespace App\Notification;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Sends one email while somebody waits for the answer, and finds out why when it does not leave.
 */
final class MailAttempt
{
    /** Seconds to wait for a mail server that does not answer. PHP would wait a minute, longer than most web servers do. */
    private const PATIENCE = '15';

    /** What mail servers answer to a sign-in they do not accept. */
    private const LOGIN_CODES = [530, 534, 535, 538];

    public function __construct(
        private readonly MailSetup $setup,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param callable(): void $send
     * @param string           $problem what the log says when it does not leave
     *
     * @return MailFailure|null null when the mail server took it, which does not yet mean that it was delivered
     */
    public function make(callable $send, string $problem): ?MailFailure
    {
        $patience = ini_set('default_socket_timeout', self::PATIENCE);
        try {
            $send();
        } catch (\Throwable $error) {
            $detail = $this->setup->withoutSecrets($error->getMessage());
            $failure = new MailFailure(self::reasonOf($error), mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', $detail)), 0, 300, '…'));
            $this->logger->error($problem, ['reason' => $failure->reason, 'detail' => $failure->detail]);

            return $failure;
        } finally {
            if ($patience !== false) {
                ini_set('default_socket_timeout', $patience);
            }
        }

        return null;
    }

    private static function reasonOf(\Throwable $error): string
    {
        // Without the addresses: that of a mail server can start with ssl://, whatever went wrong.
        $message = (string) preg_replace('~\b[\w+]+://\S+~', '', $error->getMessage());

        return match (true) {
            $error instanceof RfcComplianceException => MailFailure::ADDRESS,
            ! $error instanceof TransportExceptionInterface => MailFailure::OTHER,
            in_array($error->getCode(), self::LOGIN_CODES, true) || preg_match('/authenticat/i', $message) === 1 => MailFailure::LOGIN,
            preg_match('/\b(?:STARTTLS|TLS|SSL|certificate)\b/i', $message) === 1 => MailFailure::SECURE,
            preg_match('/could not be established|timed out|closed unexpectedly|empty code|Unable to (?:read|write)/i', $message) === 1 => MailFailure::UNREACHABLE,
            $error instanceof UnexpectedResponseException => MailFailure::REFUSED,
            default => MailFailure::OTHER,
        };
    }
}
