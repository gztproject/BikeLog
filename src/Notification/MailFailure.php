<?php

namespace App\Notification;

/**
 * Why an email did not leave this server.
 */
final class MailFailure
{
    public const LOGIN = 'login';
    public const SECURE = 'secure';
    public const UNREACHABLE = 'unreachable';
    public const REFUSED = 'refused';
    public const ADDRESS = 'address';
    public const OTHER = 'other';

    /**
     * @param string $reason one of the above, for which there is a text under flash.notifications.test and flash.invitation.failed
     * @param string $detail the words of the mail server or of PHP, in English and without the username and password
     */
    public function __construct(public readonly string $reason, public readonly string $detail)
    {
    }
}
