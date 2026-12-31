<?php

namespace App\Tests\Unit;

use App\Update\DatabaseBackup;
use App\Update\DatabaseBackupUnavailable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The dump tools are stand-ins on PATH that record how they were called, so no
 * database is involved.
 */
class DatabaseBackupTest extends TestCase
{
    private const PASSWORD = 'S3cret/pass word';

    private string $root;

    private string $path;

    protected function setUp(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('The stand-in dump tools are shell scripts.');
        }

        $this->root = sys_get_temp_dir().'/bikelog-backup-'.bin2hex(random_bytes(5));
        mkdir($this->root.'/bin', 0775, true);
        $this->path = (string) getenv('PATH');
        putenv('PATH='.$this->root.'/bin');
    }

    protected function tearDown(): void
    {
        if (isset($this->path)) {
            putenv('PATH='.$this->path);
        }
        putenv('MYSQL_PWD');
        unset($_SERVER['MYSQL_PWD']);
        if (isset($this->root)) {
            (new Filesystem())->remove($this->root);
        }
    }

    public function testMariaDbIsDumpedWithThePasswordInTheEnvironmentOnly(): void
    {
        $this->tool('mariadb-dump');

        $file = $this->backup($this->mysql())->dump($this->root.'/var/update-backups/db-20260101-000000-1.0.0');

        self::assertSame($this->root.'/var/update-backups/db-20260101-000000-1.0.0.sql', $file);
        self::assertSame("-- dump\n", file_get_contents($file));
        self::assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        self::assertSame('0700', substr(sprintf('%o', fileperms(dirname($file))), -4));
        self::assertFileDoesNotExist($file.'.part');

        $arguments = $this->recorded('arguments');
        self::assertStringNotContainsString(self::PASSWORD, $arguments);
        self::assertStringNotContainsString('password', strtolower($arguments));
        self::assertSame(self::PASSWORD, $this->recorded('MYSQL_PWD'));
        self::assertSame(
            [
                '--single-transaction',
                '--skip-lock-tables',
                '--no-tablespaces',
                '--default-character-set=utf8mb4',
                '--host=db.example.test',
                '--port=3307',
                '--user=bikelog',
                '--result-file='.$file.'.part',
                'bikelog_prod',
            ],
            explode("\n", $arguments),
        );
    }

    public function testMysqldumpIsUsedWhenMariadbDumpIsNotInstalled(): void
    {
        $this->tool('mysqldump');

        $file = $this->backup($this->mysql())->dump($this->root.'/var/db-a');

        self::assertFileExists($file);
        self::assertSame('mysqldump', $this->recorded('tool'));
    }

    public function testASocketReplacesHostAndPort(): void
    {
        $this->tool('mariadb-dump');

        $this->backup(['unix_socket' => '/run/mysqld/mysqld.sock'] + $this->mysql())->dump($this->root.'/var/db-a');

        $arguments = $this->recorded('arguments');
        self::assertStringContainsString("--socket=/run/mysqld/mysqld.sock\n", $arguments);
        self::assertStringNotContainsString('--host', $arguments);
        self::assertStringNotContainsString('--port', $arguments);
    }

    public function testWithoutAPasswordNoneIsInheritedFromTheEnvironment(): void
    {
        $this->tool('mariadb-dump');
        // As it is when the web server itself was started with the variable.
        putenv('MYSQL_PWD=of-another-database');
        $_SERVER['MYSQL_PWD'] = 'of-another-database';

        $this->backup(['password' => null] + $this->mysql())->dump($this->root.'/var/db-a');

        self::assertSame('(unset)', $this->recorded('MYSQL_PWD'));
    }

    public function testPostgreSqlIsDumpedWithThePasswordInTheEnvironmentOnly(): void
    {
        $this->tool('pg_dump');

        $file = $this->backup([
            'driver' => 'pdo_pgsql',
            'host' => '127.0.0.1',
            'port' => 5432,
            'user' => 'app',
            'password' => self::PASSWORD,
            'dbname' => 'app',
        ])->dump($this->root.'/var/db-a');

        self::assertSame($this->root.'/var/db-a.sql', $file);
        self::assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        $arguments = $this->recorded('arguments');
        self::assertStringNotContainsString(self::PASSWORD, $arguments);
        self::assertSame(self::PASSWORD, $this->recorded('PGPASSWORD'));
        self::assertSame(
            ['--no-password', '--format=plain', '--no-owner', '--no-privileges', '--host=127.0.0.1', '--port=5432', '--username=app', '--file='.$file.'.part', '--dbname=app'],
            explode("\n", $arguments),
        );
    }

    public function testAFailedDumpLeavesNoFileAndDoesNotRepeatThePassword(): void
    {
        // It gets as far as writing half a dump.
        $this->tool('mariadb-dump', 'echo "Access denied for user bikelog (using password: $MYSQL_PWD)" >&2; exit 2');

        try {
            $this->backup($this->mysql())->dump($this->root.'/var/db-a');
            self::fail('The dump should have failed.');
        } catch (DatabaseBackupUnavailable $exception) {
            self::fail('A failed dump is not a missing tool.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('mariadb-dump failed (exit status 2): Access denied for user bikelog', $exception->getMessage());
            self::assertStringNotContainsString(self::PASSWORD, $exception->getMessage());
        }

        self::assertSame([], glob($this->root.'/var/db-a*') ?: []);
    }

    public function testADumpToolThatWritesNothingCountsAsFailed(): void
    {
        $this->tool('mariadb-dump', 'exit 0', false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('it wrote no dump');

        $this->backup($this->mysql())->dump($this->root.'/var/db-a');
    }

    public function testAServerWithoutADumpToolSaysSo(): void
    {
        $this->expectException(DatabaseBackupUnavailable::class);
        $this->expectExceptionMessage('None of the dump tools for this database is installed: mariadb-dump, mysqldump.');

        $this->backup($this->mysql())->dump($this->root.'/var/db-a');
    }

    public function testADatabaseOfAnotherKindCannotBeBackedUp(): void
    {
        $this->expectException(DatabaseBackupUnavailable::class);

        $this->backup(['driver' => 'oci8', 'dbname' => 'x'])->dump($this->root.'/var/db-a');
    }

    public function testOnlyTheNewestDumpsAreKept(): void
    {
        $directory = $this->root.'/var/update-backups';
        mkdir($directory, 0700, true);
        foreach (['db-20260101-000000-1.0.0.sql', 'db-20260301-000000-1.0.2.sql', 'db-20260201-000000-1.0.1.sql', 'db-20260401-000000-1.0.3.sql', 'db-20250101-000000-0.9.0.sql.part', 'notes.txt'] as $name) {
            file_put_contents($directory.'/'.$name, 'x');
        }

        $deleted = $this->backup($this->mysql())->prune($directory, 2);

        self::assertSame(
            [$directory.'/db-20250101-000000-0.9.0.sql.part', $directory.'/db-20260101-000000-1.0.0.sql', $directory.'/db-20260201-000000-1.0.1.sql'],
            $deleted,
        );
        $left = array_map('basename', glob($directory.'/*') ?: []);
        sort($left);
        self::assertSame(['db-20260301-000000-1.0.2.sql', 'db-20260401-000000-1.0.3.sql', 'notes.txt'], $left);
    }

    /**
     * @return array<string, mixed>
     */
    private function mysql(): array
    {
        return [
            'driver' => 'pdo_mysql',
            'host' => 'db.example.test',
            'port' => 3307,
            'user' => 'bikelog',
            'password' => self::PASSWORD,
            'dbname' => 'bikelog_prod',
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function backup(array $params): DatabaseBackup
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getParams')->willReturn($params);
        $connection->expects(self::never())->method('executeStatement');
        $connection->expects(self::never())->method('executeQuery');

        return new DatabaseBackup($connection);
    }

    /**
     * A dump tool that records its name, its arguments (one per line) and the
     * password variables it was given, writes the file it was asked for unless
     * told not to, and then does $after.
     */
    private function tool(string $name, string $after = '', bool $writes = true): void
    {
        $body = $writes ? <<<'BASH'
            for argument in "$@"; do
            	case "$argument" in
            		--result-file=*|--file=*) echo "-- dump" >"${argument#*=}" ;;
            	esac
            done
            BASH : '';

        $record = $this->root.'/record';
        @mkdir($record);
        file_put_contents($this->root.'/bin/'.$name, <<<BASH
            #!/bin/bash
            printf '%s' '$name' >'$record/tool'
            printf '%s\\n' "\$@" >'$record/arguments'
            printf '%s' "\${MYSQL_PWD-(unset)}" >'$record/MYSQL_PWD'
            printf '%s' "\${PGPASSWORD-(unset)}" >'$record/PGPASSWORD'
            $body
            $after

            BASH);
        chmod($this->root.'/bin/'.$name, 0755);
    }

    private function recorded(string $what): string
    {
        return rtrim((string) file_get_contents($this->root.'/record/'.$what), "\n");
    }
}
