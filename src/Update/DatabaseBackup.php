<?php

namespace App\Update;

use Doctrine\DBAL\Connection;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Dumps the application's database to a file, for the administrator to fall
 * back on when an update goes wrong. Update.sh asks for one before it changes
 * anything.
 *
 * The connection comes from Doctrine. The password reaches the dump tool
 * through its environment and never appears on a command line, in a message
 * or in the dump's file name.
 */
final class DatabaseBackup
{
    /** Seconds. Far longer than a dump of a database of this size takes. */
    private const TIMEOUT = 3600.0;

    /** A dump carries this ending until it is complete. */
    private const UNFINISHED = '.part';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Writes the dump to "$prefix" plus a file extension and returns the path.
     * The file, and its directory when it is created here, are private to the
     * user that runs this.
     *
     * @throws DatabaseBackupUnavailable when this server has no way to dump the database
     * @throws \RuntimeException         when the dump was attempted and failed
     */
    public function dump(string $prefix): string
    {
        $params = $this->connection->getParams();
        $kind = self::kind($params);

        $directory = dirname($prefix);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Could not create the directory %s.', $directory));
        }

        $previousMask = umask(0077);
        try {
            return match ($kind) {
                'mysql' => $this->dumpWithTool($prefix.'.sql', ['mariadb-dump', 'mysqldump'], self::mysqlArguments($params), 'MYSQL_PWD', $params),
                'postgresql' => $this->dumpWithTool($prefix.'.sql', ['pg_dump'], self::postgresArguments($params), 'PGPASSWORD', $params),
                'sqlite' => $this->copySqlite($prefix.'.sqlite', $params),
            };
        } finally {
            umask($previousMask);
        }
    }

    /**
     * Keeps the newest $keep dumps in a directory and deletes the others.
     * The names start with a timestamp, so the newest sort last.
     *
     * @return list<string> the deleted files
     */
    public function prune(string $directory, int $keep): array
    {
        $files = array_values(array_filter(glob($directory.'/db-*') ?: [], 'is_file'));
        // What a dump that was cut short left behind is never worth keeping.
        $unfinished = array_values(array_filter($files, static fn (string $file): bool => str_ends_with($file, self::UNFINISHED)));
        $files = array_values(array_diff($files, $unfinished));
        sort($files, SORT_STRING);

        $deleted = [];
        foreach ([...$unfinished, ...array_slice($files, 0, max(0, count($files) - max(1, $keep)))] as $file) {
            if (@unlink($file)) {
                $deleted[] = $file;
            }
        }

        return $deleted;
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function kind(array $params): string
    {
        $driver = strtolower((string) ($params['driver'] ?? $params['driverClass'] ?? ''));

        return match (true) {
            str_contains($driver, 'mysql'), str_contains($driver, 'mariadb') => 'mysql',
            str_contains($driver, 'pgsql'), str_contains($driver, 'postgres') => 'postgresql',
            str_contains($driver, 'sqlite') => 'sqlite',
            default => throw new DatabaseBackupUnavailable(sprintf('No backup is possible for the database driver "%s".', $driver)),
        };
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<string>
     */
    private static function mysqlArguments(array $params): array
    {
        // One consistent snapshot without locking the tables, and nothing that
        // needs more than the rights the application itself has.
        $arguments = ['--single-transaction', '--skip-lock-tables', '--no-tablespaces', '--default-character-set=utf8mb4'];

        if ('' !== (string) ($params['unix_socket'] ?? '')) {
            $arguments[] = '--socket='.$params['unix_socket'];
        } else {
            if ('' !== (string) ($params['host'] ?? '')) {
                $arguments[] = '--host='.$params['host'];
            }
            if ('' !== (string) ($params['port'] ?? '')) {
                $arguments[] = '--port='.$params['port'];
            }
        }
        if ('' !== (string) ($params['user'] ?? '')) {
            $arguments[] = '--user='.$params['user'];
        }

        $arguments[] = '--result-file={file}';
        $arguments[] = self::databaseName($params);

        return $arguments;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<string>
     */
    private static function postgresArguments(array $params): array
    {
        $arguments = ['--no-password', '--format=plain', '--no-owner', '--no-privileges'];

        if ('' !== (string) ($params['host'] ?? '')) {
            $arguments[] = '--host='.$params['host'];
        }
        if ('' !== (string) ($params['port'] ?? '')) {
            $arguments[] = '--port='.$params['port'];
        }
        if ('' !== (string) ($params['user'] ?? '')) {
            $arguments[] = '--username='.$params['user'];
        }

        $arguments[] = '--file={file}';
        $arguments[] = '--dbname='.self::databaseName($params);

        return $arguments;
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function databaseName(array $params): string
    {
        $name = (string) ($params['dbname'] ?? '');
        if ('' === $name) {
            throw new \RuntimeException('The database connection names no database.');
        }

        return $name;
    }

    /**
     * @param list<string>         $tools     names to look for, the preferred one first
     * @param list<string>         $arguments with "{file}" where the target path goes
     * @param array<string, mixed> $params
     */
    private function dumpWithTool(string $file, array $tools, array $arguments, string $passwordVariable, array $params): string
    {
        $finder = new ExecutableFinder();
        $tool = null;
        foreach ($tools as $candidate) {
            $tool = $finder->find($candidate);
            if (null !== $tool) {
                break;
            }
        }
        if (null === $tool) {
            throw new DatabaseBackupUnavailable(sprintf('None of the dump tools for this database is installed: %s.', implode(', ', $tools)));
        }

        $password = (string) ($params['password'] ?? '');
        $target = $file.self::UNFINISHED;
        $command = [$tool];
        foreach ($arguments as $argument) {
            $command[] = str_replace('{file}', $target, $argument);
        }

        // false removes the variable, so a password of another database that
        // happens to be in the environment is never used.
        $process = new Process($command, null, [$passwordVariable => '' !== $password ? $password : false]);
        $process->setTimeout(self::TIMEOUT);
        $process->run();

        if (!$process->isSuccessful() || !is_file($target) || 0 === filesize($target)) {
            @unlink($target);
            $reason = trim($process->getErrorOutput()) ?: trim($process->getOutput()) ?: 'it wrote no dump';
            if ('' !== $password) {
                $reason = str_replace($password, '***', $reason);
            }

            throw new \RuntimeException(sprintf('%s failed (exit status %d): %s', basename($tool), (int) $process->getExitCode(), $reason));
        }

        @chmod($target, 0600);
        if (!@rename($target, $file)) {
            @unlink($target);
            throw new \RuntimeException(sprintf('The finished dump could not be moved to %s.', $file));
        }

        return $file;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function copySqlite(string $file, array $params): string
    {
        $source = (string) ($params['path'] ?? '');
        if ('' === $source || !is_file($source)) {
            throw new DatabaseBackupUnavailable('The SQLite database is not a file, so there is nothing to copy.');
        }

        @unlink($file);
        // A consistent copy even while the application writes; needs SQLite 3.27.
        $this->connection->executeStatement('VACUUM INTO '.$this->connection->quote($file));

        if (!is_file($file) || 0 === filesize($file)) {
            @unlink($file);
            throw new \RuntimeException('SQLite wrote no copy of the database.');
        }

        @chmod($file, 0600);

        return $file;
    }
}
