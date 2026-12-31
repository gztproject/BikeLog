<?php

namespace App\Notification;

/**
 * What one run of the daily notifications did.
 */
final class RunReport
{
    /** @var string[] */
    public array $lines = [];

    public int $sent = 0;

    /** In a dry run: how many would have been sent. */
    public int $planned = 0;

    public int $failed = 0;

    public function add(string $line): void
    {
        $this->lines[] = $line;
    }
}
