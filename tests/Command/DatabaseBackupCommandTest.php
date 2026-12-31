<?php

namespace App\Tests\Command;

use App\Command\DatabaseBackupCommand;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Runs the command Update.sh calls, as the application wires it, against a
 * throwaway SQLite database.
 */
class DatabaseBackupCommandTest extends KernelTestCase
{
    private string $database;

    private string $directory;

    private string $name;

    private string $path;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is not loaded.');
        }

        $this->path = (string) getenv('PATH');
        $this->database = sys_get_temp_dir().'/bikelog-backup-command-'.bin2hex(random_bytes(5)).'.sqlite';
        $this->useDatabase('sqlite:///'.$this->database);

        $source = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->database]);
        $source->executeStatement('CREATE TABLE ride (id INTEGER PRIMARY KEY, note TEXT)');
        $source->executeStatement("INSERT INTO ride (note) VALUES ('before the update')");
        $source->close();

        self::bootKernel();

        // Inside the project's var/, where the command insists on writing.
        $this->name = 'update-backups-test-'.bin2hex(random_bytes(5));
        $this->directory = self::$kernel->getProjectDir().'/var/'.$this->name;
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if (isset($this->path)) {
            putenv('PATH='.$this->path);
        }
        if (isset($this->directory)) {
            (new Filesystem())->remove($this->directory);
        }
        if (isset($this->database)) {
            @unlink($this->database);
            (new Filesystem())->remove($this->database.'-tools');
        }
    }

    public function testTheCommandUpdateShCallsWritesAPrivateCopyOfTheDatabase(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['prefix' => 'var/'.$this->name.'/db-20260101-000000-1.0.0']);

        self::assertSame(0, $status, $tester->getDisplay());
        $file = $this->directory.'/db-20260101-000000-1.0.0.sqlite';
        self::assertSame(
            sprintf("Database backup written to var/%s/db-20260101-000000-1.0.0.sqlite (%s kB).\n", $this->name, number_format(filesize($file) / 1024, 0, '.', ' ')),
            $tester->getDisplay(),
        );
        self::assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        self::assertSame('0700', substr(sprintf('%o', fileperms($this->directory)), -4));

        $copy = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        self::assertSame('before the update', $copy->fetchOne('SELECT note FROM ride'));
        $copy->close();
    }

    public function testKeepDeletesAllButTheNewestDumps(): void
    {
        mkdir($this->directory, 0700, true);
        file_put_contents($this->directory.'/db-20250101-000000-0.9.0.sqlite', 'old');
        file_put_contents($this->directory.'/db-20250201-000000-0.9.1.sqlite', 'old');
        $tester = $this->tester();

        $status = $tester->execute(['prefix' => 'var/'.$this->name.'/db-20260101-000000-1.0.0', '--keep' => '2']);

        self::assertSame(0, $status, $tester->getDisplay());
        self::assertStringContainsString(sprintf('Removed the older backup var/%s/db-20250101-000000-0.9.0.sqlite.', $this->name), $tester->getDisplay());
        $left = array_map('basename', glob($this->directory.'/*') ?: []);
        sort($left);
        self::assertSame(['db-20250201-000000-0.9.1.sqlite', 'db-20260101-000000-1.0.0.sqlite'], $left);
    }

    public function testNothingIsWrittenOutsideVar(): void
    {
        $tester = $this->tester();
        $outside = sys_get_temp_dir().'/bikelog-backup-outside-'.bin2hex(random_bytes(5));

        foreach ([$outside.'/db-a', 'public/db-a', 'var/../public/db-a', 'var'] as $prefix) {
            $status = $tester->execute(['prefix' => $prefix]);

            self::assertSame(1, $status, $prefix);
            self::assertSame("The backup must be written inside var/.\n", $tester->getDisplay());
        }

        self::assertDirectoryDoesNotExist($outside);
        self::assertSame([], glob(self::$kernel->getProjectDir().'/public/db-a*') ?: []);
    }

    public function testAServerThatCannotDumpTheDatabaseAnswersWithItsOwnExitStatus(): void
    {
        // Not a file any more: there is nothing to copy.
        unlink($this->database);
        $tester = $this->tester();

        $status = $tester->execute(['prefix' => 'var/'.$this->name.'/db-a']);

        self::assertSame(DatabaseBackupCommand::UNAVAILABLE, $status, $tester->getDisplay());
        self::assertSame(3, $status, 'Update.sh carries on without a backup on exactly this status.');
        self::assertSame("The SQLite database is not a file, so there is nothing to copy.\n", $tester->getDisplay());
        self::assertSame([], glob($this->directory.'/*') ?: []);
    }

    public function testADatabaseUrlForMariaDbReachesTheDumpToolWithItsPasswordInTheEnvironmentOnly(): void
    {
        // No server is contacted: the dump tool is a stand-in that records how
        // it was called.
        $tools = $this->database.'-tools';
        mkdir($tools);
        file_put_contents($tools.'/mariadb-dump', <<<BASH
            #!/bin/bash
            printf '%s\\n' "\$@" >'$tools/arguments'
            printf '%s' "\${MYSQL_PWD-(unset)}" >'$tools/password'
            for argument in "\$@"; do
            	case "\$argument" in --result-file=*) echo "-- dump" >"\${argument#*=}" ;; esac
            done

            BASH);
        chmod($tools.'/mariadb-dump', 0755);

        // "%%": the URL goes through the "resolve" processor, as in .env.local.
        $this->useDatabase('mysql://bikelog:S3cret%%2Fpass%%20word@db.example.test:3307/bikelog_prod?serverVersion=10.11.2-MariaDB&charset=utf8mb4');
        self::bootKernel();
        putenv('PATH='.$tools);
        $tester = $this->tester();

        $status = $tester->execute(['prefix' => 'var/'.$this->name.'/db-20260101-000000-1.0.0']);

        self::assertSame(0, $status, $tester->getDisplay());
        $file = $this->directory.'/db-20260101-000000-1.0.0.sql';
        self::assertSame("-- dump\n", file_get_contents($file));
        self::assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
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
                // The test environment adds "_test" to every database name.
                'bikelog_prod_test',
            ],
            explode("\n", rtrim((string) file_get_contents($tools.'/arguments'))),
        );
        self::assertSame('S3cret/pass word', file_get_contents($tools.'/password'));
        self::assertStringNotContainsString('S3cret', $tester->getDisplay());
    }

    public function testUpdateShCallsTheCommandByItsNameAndReadsItsExitStatus(): void
    {
        $script = (string) file_get_contents(self::$kernel->getProjectDir().'/Update.sh');

        self::assertTrue((new Application(self::$kernel))->has('app:database:backup'));
        self::assertStringContainsString('php bin/console app:database:backup "$prefix" --keep="$BACKUP_KEEP" --env=prod --no-interaction', $script);
        self::assertStringContainsString('readonly EXIT_BACKUP_UNAVAILABLE='.DatabaseBackupCommand::UNAVAILABLE."\n", $script);
        self::assertStringContainsString('readonly BACKUP_DIR="var/update-backups"', $script);
    }

    private function useDatabase(string $url): void
    {
        self::ensureKernelShutdown();
        putenv('DATABASE_URL='.$url);
        $_ENV['DATABASE_URL'] = $url;
        $_SERVER['DATABASE_URL'] = $url;
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::$kernel);

        return new CommandTester($application->find('app:database:backup'));
    }
}
