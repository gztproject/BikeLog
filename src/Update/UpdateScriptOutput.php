<?php

namespace App\Update;

/**
 * Reads the lines Update.sh prints when it runs unattended.
 *
 * Besides plain output the script prints two kinds of marked lines:
 * "__BL_PROGRESS__|percent|step|message" while it works, and one
 * "__BL_RESULT__|outcome|step|flags|message" as its last word on how the
 * run ended.
 */
final class UpdateScriptOutput
{
    public const PROGRESS_PREFIX = '__BL_PROGRESS__|';
    public const RESULT_PREFIX = '__BL_RESULT__|';

    /** The release is installed. The detail is the version that now runs. */
    public const UPDATED = 'updated';
    /** Stopped before the checkout: the installed release was not touched. */
    public const UNCHANGED = 'unchanged';
    /** A step failed and the previous release was restored. */
    public const ROLLED_BACK = 'rolled_back';
    /** A step failed and the previous release could not be fully restored. */
    public const ROLLBACK_FAILED = 'rollback_failed';

    private const OUTCOMES = [self::UPDATED, self::UNCHANGED, self::ROLLED_BACK, self::ROLLBACK_FAILED];

    /**
     * migrations: migrations of the new release may have run and were not reverted.
     * backup: a database dump from before the update exists.
     * locked: the run was refused because another update is running.
     */
    private const FLAGS = ['migrations', 'backup', 'locked'];

    /**
     * The event for one line of output, or null for a blank line.
     *
     * @return array{type: 'progress', progress: int, step: string, message: string}
     *     |array{type: 'result', outcome: string, step: string, flags: list<string>, detail: string}
     *     |array{type: 'output', channel: 'stdout'|'stderr', message: string}
     *     |null
     */
    public static function parseLine(string $line, bool $stderr = false): ?array
    {
        if ('' === trim($line)) {
            return null;
        }

        if (str_starts_with($line, self::PROGRESS_PREFIX)) {
            $parts = explode('|', $line, 4);
            if (4 === count($parts) && is_numeric($parts[1])) {
                return [
                    'type' => 'progress',
                    'progress' => max(0, min(100, (int) $parts[1])),
                    'step' => $parts[2],
                    'message' => $parts[3],
                ];
            }
        }

        if (str_starts_with($line, self::RESULT_PREFIX)) {
            $parts = explode('|', $line, 5);
            if (5 === count($parts) && in_array($parts[1], self::OUTCOMES, true)) {
                return [
                    'type' => 'result',
                    'outcome' => $parts[1],
                    'step' => 1 === preg_match('/^[a-z]{1,32}$/', $parts[2]) ? $parts[2] : '',
                    'flags' => array_values(array_intersect(self::FLAGS, explode(',', $parts[3]))),
                    'detail' => trim($parts[4]),
                ];
            }
        }

        return [
            'type' => 'output',
            'channel' => $stderr ? 'stderr' : 'stdout',
            'message' => $line,
        ];
    }
}
