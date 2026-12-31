<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs the real Update.sh in a throwaway git repository whose composer, npm and
 * bin/console are stand-ins that can be told to fail. Each stand-in leaves the
 * name of the release it ran for in the place the real tool writes to, so the
 * tests can tell which release vendor/, public/build/ and the cache belong to.
 */
class UpdateScriptRunTest extends TestCase
{
    private string $root;

    private string $site;

    private string $state;

    /** @var array<string, string> tag => commit */
    private array $commits = [];

    protected function setUp(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR || !function_exists('posix_geteuid')) {
            self::markTestSkipped('Update.sh needs a POSIX system.');
        }
        if (0 === posix_geteuid()) {
            self::markTestSkipped('Update.sh refuses to run as root.');
        }
        foreach (['bash', 'git'] as $command) {
            if (!self::hasCommand($command)) {
                self::markTestSkipped($command.' is not installed.');
            }
        }

        $this->root = sys_get_temp_dir().'/bikelog-update-'.bin2hex(random_bytes(5));
        $this->site = $this->root.'/site';
        $this->state = $this->root.'/state';
        mkdir($this->root.'/home', 0775, true);
        mkdir($this->state, 0775, true);

        $this->writeStandIns();
        $this->buildRepository();
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            (new Process(['rm', '-rf', $this->root]))->run();
        }
    }

    public function testASuccessfulUpdateInstallsTheReleaseAndEndsWithTheResult(): void
    {
        $run = $this->update('1.0.1');

        self::assertSame(0, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.1'], $this->head());
        $this->assertInstalled('1.0.1');
        self::assertDirectoryDoesNotExist($this->site.'/var/update-rollback');

        self::assertSame(
            ['requirements', 'fetch', 'preflight', 'backup', 'checkout', 'composer', 'frontend', 'migrate', 'cache', 'done'],
            $this->steps($run),
        );

        $lines = array_values(array_filter(explode("\n", $run->getOutput()), static fn (string $line): bool => '' !== trim($line)));
        self::assertSame('__BL_RESULT__|updated|done|backup|1.0.1', end($lines), 'The result is the last thing the script says.');

        $log = (string) file_get_contents($this->site.'/var/log/update.log');
        self::assertStringContainsString('Done. Running 1.0.1.', $log);
        self::assertStringContainsString('Result: updated', $log);
    }

    public function testTheDatabaseIsBackedUpWithTheInstalledReleaseBeforeAnythingChanges(): void
    {
        $run = $this->update('1.0.1');

        self::assertSame(0, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        $backups = glob($this->site.'/var/update-backups/db-*-1.0.0.sql') ?: [];
        self::assertCount(1, $backups);
        self::assertSame("-- dump taken by 1.0.0\n", file_get_contents($backups[0]));
        self::assertStringContainsString('A database backup from before the update is in var/update-backups/db-', $run->getOutput());

        $calls = $this->calls();
        self::assertLessThan(
            strpos($calls, 'composer install --no-dev --optimize-autoloader'),
            strpos($calls, 'console app:database:backup (1.0.0)'),
            'The backup comes before the install.',
        );
    }

    public function testTheBackupIsSkippedWithAClearMessageWhenTheServerHasNoDumpTool(): void
    {
        $run = $this->update('1.0.1', ['STUB_BACKUP' => 'none']);

        self::assertSame(0, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        $this->assertInstalled('1.0.1');
        self::assertSame([], glob($this->site.'/var/update-backups/*') ?: []);
        self::assertStringContainsString(
            'No database backup was made: this server has no dump tool for the database. The update continues without one.',
            $run->getErrorOutput(),
        );
        // Said again at the end, where it is still on screen.
        self::assertMatchesRegularExpression('/Done\. Running 1\.0\.1\.\nNo database backup was made: this server has no dump tool/', $run->getOutput());
        self::assertMatchesRegularExpression('/^__BL_RESULT__\|updated\|done\|\|1\.0\.1$/m', $run->getOutput());
    }

    public function testABackupThatFailsStopsTheUpdateBeforeAnythingChanges(): void
    {
        $run = $this->update('1.0.1', ['STUB_BACKUP' => 'fail']);

        self::assertSame(3, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        $this->assertInstalled('1.0.0');
        self::assertMatchesRegularExpression(
            '/^__BL_RESULT__\|unchanged\|backup\|\|The database could not be backed up, so the update did not start\. The database backup failed\. mariadb-dump failed/m',
            $run->getOutput(),
        );
        self::assertStringNotContainsString('composer install --no-dev --optimize-autoloader', $this->calls());
    }

    public function testTheBackupCanBeSwitchedOffOnTheServer(): void
    {
        $run = $this->update('1.0.1', ['STUB_BACKUP' => 'fail', 'UPDATE_WITHOUT_DB_BACKUP' => '1']);

        self::assertSame(0, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        $this->assertInstalled('1.0.1');
        self::assertStringNotContainsString('console app:database:backup', $this->calls());
        self::assertStringContainsString('No database backup was made, because UPDATE_WITHOUT_DB_BACKUP=1 is set.', $run->getOutput());
    }

    public function testAMissingExtensionStopsTheUpdateBeforeAnythingChanges(): void
    {
        $before = $this->snapshot();

        $run = $this->update('1.0.2');

        self::assertSame(3, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        $this->assertInstalled('1.0.0');
        self::assertSame($before, $this->snapshot(), 'No file of the install was touched.');
        self::assertStringContainsString('PHP extension "bikelog-missing" is not loaded', $run->getOutput());
        self::assertMatchesRegularExpression(
            '/^__BL_RESULT__\|unchanged\|preflight\|\|This server cannot run 1\.0\.2\. PHP extension "bikelog-missing"/m',
            $run->getOutput(),
        );
        self::assertStringContainsString('Nothing was changed. Still running 1.0.0.', $run->getErrorOutput());
        self::assertNotContains('checkout', $this->steps($run));
        self::assertNotContains('backup', $this->steps($run));
        self::assertStringNotContainsString('composer install --no-dev --optimize-autoloader', $this->calls());
        self::assertStringNotContainsString('console ', $this->calls());
        self::assertDirectoryDoesNotExist($this->site.'/var/update-rollback');
        self::assertDirectoryDoesNotExist($this->site.'/var/update-backups');
    }

    public function testComposerRefusingTheLockFileStopsTheUpdateBeforeAnythingChanges(): void
    {
        $before = $this->snapshot();

        $run = $this->update('1.0.1', ['STUB_FAIL' => 'dry-run']);

        self::assertSame(3, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        $this->assertInstalled('1.0.0');
        self::assertSame($before, $this->snapshot());
        self::assertStringContainsString('Your lock file does not contain a compatible set of packages', $run->getOutput());
        self::assertMatchesRegularExpression('/^__BL_RESULT__\|unchanged\|preflight\|\|Composer cannot install/m', $run->getOutput());
    }

    public function testAnUnreachableOriginStopsWithNothingChanged(): void
    {
        $this->git(['remote', 'set-url', 'origin', $this->root.'/gone.git'], $this->site);

        $run = $this->update('1.0.1');

        self::assertSame(3, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertMatchesRegularExpression('/^__BL_RESULT__\|unchanged\|fetch\|\|Could not fetch the tags from origin\.$/m', $run->getOutput());
        $this->assertInstalled('1.0.0');
    }

    public function testAnUnknownTagStopsWithNothingChanged(): void
    {
        $run = $this->update('9.9.9');

        self::assertSame(3, $run->getExitCode());
        self::assertMatchesRegularExpression('/^__BL_RESULT__\|unchanged\|fetch\|\|Unknown tag: 9\.9\.9$/m', $run->getOutput());
        $this->assertInstalled('1.0.0');
    }

    /**
     * @dataProvider failingSteps
     */
    public function testAFailedStepReturnsToTheInstalledRelease(string $fail, string $step, string $flags): void
    {
        $run = $this->update('1.0.1', ['STUB_FAIL' => $fail]);

        self::assertSame(4, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        $this->assertInstalled('1.0.0');
        self::assertDirectoryDoesNotExist($this->site.'/var/update-rollback');
        self::assertMatchesRegularExpression(
            '/^__BL_RESULT__\|rolled_back\|'.$step.'\|'.$flags.'\|/m',
            $run->getOutput(),
        );
        self::assertStringContainsString(
            sprintf('The update to 1.0.1 failed at step "%s" and was rolled back. Running 1.0.0 again.', $step),
            $run->getErrorOutput(),
        );
        self::assertContains('rollback', $this->steps($run));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function failingSteps(): iterable
    {
        yield 'composer install' => ['composer', 'composer', ''];
        yield 'frontend build' => ['build', 'frontend', ''];
        yield 'database migrations' => ['migrate', 'migrate', 'migrations,backup'];
        yield 'cache clear of the new release' => ['cache:1.0.1', 'cache', 'migrations,backup'];
    }

    public function testMigrationsThatRanAreNamedAndNotRevertedAndTheBackupIsPointedOut(): void
    {
        $run = $this->update('1.0.1', ['STUB_FAIL' => 'cache:1.0.1']);

        self::assertSame(4, $run->getExitCode());
        self::assertStringContainsString('were NOT reverted: Version20260102000000.', $run->getErrorOutput());
        self::assertStringContainsString('The database was not restored', $run->getErrorOutput());
        self::assertMatchesRegularExpression(
            '#A database backup from before the update is in var/update-backups/db-\d{8}-\d{6}-1\.0\.0\.sql\.#',
            $run->getErrorOutput(),
        );
        self::assertCount(1, glob($this->site.'/var/update-backups/db-*-1.0.0.sql') ?: [], 'The rollback keeps the dump.');
        // The stand-in records every release it migrated for: only the new one.
        self::assertSame("1.0.1\n", file_get_contents($this->state.'/migrations.log'));
    }

    public function testARollbackAfterMigrationsSaysSoWhenThereIsNoBackup(): void
    {
        $run = $this->update('1.0.1', ['STUB_FAIL' => 'cache:1.0.1', 'STUB_BACKUP' => 'none']);

        self::assertSame(4, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertMatchesRegularExpression('/^__BL_RESULT__\|rolled_back\|cache\|migrations\|.*No database backup was made/m', $run->getOutput());
    }

    public function testTheNewReleaseMigratesWithoutTheCompiledCacheOfTheOldOne(): void
    {
        $run = $this->update('1.0.1');

        self::assertSame(0, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame("1.0.1: no compiled cache\n", file_get_contents($this->state.'/cache-at-migrate.log'));
    }

    public function testTrackedLocalChangesComeBackWithTheRollback(): void
    {
        file_put_contents($this->site.'/notes.txt', "patched on this server\n");

        $run = $this->update('1.0.1', ['STUB_FAIL' => 'build']);

        self::assertSame(4, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame("patched on this server\n", file_get_contents($this->site.'/notes.txt'));
        self::assertSame([], glob($this->site.'/var/update-discarded-changes-*.patch'));
    }

    public function testASuccessfulUpdateStillDiscardsTrackedLocalChangesAndKeepsThemAsAPatch(): void
    {
        file_put_contents($this->site.'/notes.txt', "patched on this server\n");

        $run = $this->update('1.0.1');

        self::assertSame(0, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame("notes\n", file_get_contents($this->site.'/notes.txt'));
        $patches = glob($this->site.'/var/update-discarded-changes-*.patch') ?: [];
        self::assertCount(1, $patches);
        self::assertStringContainsString('patched on this server', (string) file_get_contents($patches[0]));
    }

    public function testAnIncompleteRollbackIsSaidSo(): void
    {
        // The build of the new release fails, then the old release cannot
        // rebuild its cache either.
        $run = $this->update('1.0.1', ['STUB_FAIL' => 'build,cache:1.0.0']);

        self::assertSame(5, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        self::assertMatchesRegularExpression('/^__BL_RESULT__\|rollback_failed\|frontend\|\|cache:clear failed for 1\.0\.0/m', $run->getOutput());
        self::assertStringContainsString('ROLLBACK IS INCOMPLETE', $run->getErrorOutput());
        self::assertDirectoryDoesNotExist($this->site.'/var/cache/prod');
        // The files themselves are back.
        self::assertSame('1.0.0', trim((string) file_get_contents($this->site.'/vendor/release')));
    }

    public function testAnInterruptedUpdateIsRolledBack(): void
    {
        $run = $this->start('1.0.1', ['STUB_WAIT' => 'build']);
        $this->waitFor($this->state.'/waiting');

        // bash runs the handler when the command in progress returns.
        $run->signal(15);
        touch($this->state.'/continue');
        $run->wait();

        self::assertSame(4, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        $this->assertInstalled('1.0.0');
        self::assertStringContainsString('Interrupted (SIGTERM).', $run->getErrorOutput());
        self::assertMatchesRegularExpression('/^__BL_RESULT__\|rolled_back\|frontend\|\|/m', $run->getOutput());
    }

    public function testASecondUpdateIsRefusedWhileOneIsRunning(): void
    {
        if (!self::hasCommand('flock')) {
            self::markTestSkipped('flock is not installed.');
        }

        $first = $this->start('1.0.1', ['STUB_WAIT' => 'build']);
        $this->waitFor($this->state.'/waiting');
        $callsBefore = $this->calls();

        $second = $this->update('1.0.1');

        self::assertSame(3, $second->getExitCode(), $second->getOutput().$second->getErrorOutput());
        self::assertSame(
            "__BL_RESULT__|unchanged|requirements|locked|Another update is already running on this server.\n",
            $second->getOutput(),
            'The refused run says nothing else: it did not get as far as its first step.',
        );
        self::assertStringContainsString('Another update is already running on this server. This run changed nothing.', $second->getErrorOutput());
        self::assertSame($callsBefore, $this->calls(), 'The refused run started no tool.');

        touch($this->state.'/continue');
        $first->wait();

        self::assertSame(0, $first->getExitCode(), $first->getOutput().$first->getErrorOutput());
        $this->assertInstalled('1.0.1');

        // The lock goes away with the run that held it.
        $this->git(['checkout', '-q', '--detach', '1.0.0'], $this->site);
        $third = $this->update('1.0.1');
        self::assertSame(0, $third->getExitCode(), $third->getOutput().$third->getErrorOutput());
    }

    public function testTheUpdateFinishesWhenWhoeverStartedItGoesAway(): void
    {
        // What /admin/update leaves behind when its PHP worker is stopped: the
        // script keeps running with nobody reading its output.
        $process = proc_open(
            ['bash', $this->site.'/Update.sh', '-v', '1.0.1'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->site,
            array_filter($this->environment(['STUB_WAIT' => 'build']), 'is_string'),
        );
        self::assertIsResource($process);
        $this->waitFor($this->state.'/waiting');

        fclose($pipes[1]);
        fclose($pipes[2]);
        touch($this->state.'/continue');

        $deadline = microtime(true) + 60;
        do {
            usleep(50_000);
            $status = proc_get_status($process);
        } while ($status['running'] && microtime(true) < $deadline);
        self::assertFalse($status['running'], 'Update.sh did not finish.');
        proc_close($process);

        self::assertSame($this->commits['1.0.1'], $this->head());
        $this->assertInstalled('1.0.1');
        $log = (string) file_get_contents($this->site.'/var/log/update.log');
        self::assertStringContainsString('output continues here', $log);
        self::assertStringContainsString('Done. Running 1.0.1.', $log);
        self::assertStringContainsString('__BL_RESULT__|updated|done|backup|1.0.1', $log);
    }

    public function testAnInstallThatCannotBeCopiedForARollbackIsNotTouched(): void
    {
        // cp cannot read it, so there would be nothing to put back.
        chmod($this->site.'/vendor/release', 0000);

        try {
            $run = $this->update('1.0.1');
        } finally {
            chmod($this->site.'/vendor/release', 0644);
        }

        self::assertSame(3, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertMatchesRegularExpression(
            '#^__BL_RESULT__\|unchanged\|backup\|\|Could not copy the installed release to var/update-rollback/ for a rollback\.#m',
            $run->getOutput(),
        );
        self::assertSame($this->commits['1.0.0'], $this->head());
        $this->assertInstalled('1.0.0');
        self::assertNotContains('checkout', $this->steps($run));
        self::assertStringNotContainsString('composer install --no-dev --optimize-autoloader', $this->calls());
    }

    public function testTheLogIsShortenedInPlaceOnceItHasGrown(): void
    {
        mkdir($this->site.'/var/log', 0775, true);
        $log = $this->site.'/var/log/update.log';
        file_put_contents($log, "first line of an old run\n".str_repeat(str_repeat('x', 99)."\n", 12000));
        $inode = fileinode($log);

        $run = $this->update('1.0.1');

        self::assertSame(0, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        clearstatcache();
        self::assertLessThan(600000, filesize($log));
        self::assertSame($inode, fileinode($log), 'A run that writes its output here keeps the same file.');
        $content = (string) file_get_contents($log);
        self::assertStringNotContainsString('first line of an old run', $content);
        self::assertStringContainsString('Done. Running 1.0.1.', $content);
    }

    public function testTheScriptAsksInATerminalAndInstallsTheChosenTag(): void
    {
        $run = $this->answer("1.0.1\ny\n");

        self::assertSame(0, $run->getExitCode(), $run->getOutput());
        self::assertSame($this->commits['1.0.1'], $this->head());
        $this->assertInstalled('1.0.1');
        self::assertStringContainsString('Version to install [1.0.2]', $run->getOutput(), 'The newest release is offered.');
        self::assertStringContainsString('Done. Running 1.0.1.', $run->getOutput());
        self::assertStringNotContainsString('__BL_', $run->getOutput(), 'The marked lines are for the page only.');
    }

    public function testAnUpdateDeclinedInTheTerminalChangesNothing(): void
    {
        $before = $this->snapshot();

        $run = $this->answer("1.0.1\nn\n");

        self::assertSame(0, $run->getExitCode(), $run->getOutput());
        self::assertStringContainsString('Aborted. Nothing was changed.', $run->getOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        self::assertSame($before, $this->snapshot());
        self::assertStringNotContainsString('composer install', $this->calls());
    }

    public function testInTheTerminalAFailedBackupIsAQuestion(): void
    {
        $declined = $this->answer("1.0.1\ny\nn\n", ['STUB_BACKUP' => 'fail']);

        self::assertSame(3, $declined->getExitCode(), $declined->getOutput());
        self::assertStringContainsString('Continue without a database backup? [y/N]:', $declined->getOutput());
        self::assertStringContainsString('Nothing was changed. Still running 1.0.0.', $declined->getOutput());
        $this->assertInstalled('1.0.0');

        $accepted = $this->answer("1.0.1\ny\ny\n", ['STUB_BACKUP' => 'fail']);

        self::assertSame(0, $accepted->getExitCode(), $accepted->getOutput());
        $this->assertInstalled('1.0.1');
        self::assertStringContainsString('No database backup was made: the backup failed and the update was continued without it.', $accepted->getOutput());
    }

    public function testInstallingTheCurrentTagAgainIsRolledBackWithoutACheckout(): void
    {
        $run = $this->answer("1.0.0\ny\n", ['STUB_FAIL' => 'build']);

        self::assertSame(4, $run->getExitCode(), $run->getOutput());
        self::assertStringContainsString('Already on 1.0.0.', $run->getOutput());
        self::assertStringNotContainsString('Checking out', $run->getOutput());
        self::assertStringNotContainsString('Rollback: checking out', $run->getOutput());
        self::assertStringContainsString('The update to 1.0.0 failed at step "frontend" and was rolled back. Running 1.0.0 again.', $run->getOutput());
        self::assertSame($this->commits['1.0.0'], $this->head());
        $this->assertInstalled('1.0.0');
    }

    /**
     * Runs the script without -v in a pseudo-terminal and types $answers.
     *
     * @param array<string, string> $env
     */
    private function answer(string $answers, array $env = []): Process
    {
        $probe = new Process(['script', '--version']);
        if (0 !== $probe->run() || !str_contains($probe->getOutput(), 'util-linux')) {
            self::markTestSkipped('The script command of util-linux is needed for a pseudo-terminal.');
        }

        $process = new Process(['script', '-qfec', 'bash '.escapeshellarg($this->site.'/Update.sh'), '/dev/null'], $this->site, $this->environment($env));
        $process->setInput($answers);
        $process->setTimeout(120);
        $process->run();

        return $process;
    }

    private static function hasCommand(string $command): bool
    {
        return 0 === (new Process(['sh', '-c', 'command -v '.$command]))->run();
    }

    /**
     * @param array<string, string> $env
     */
    private function update(string $version, array $env = []): Process
    {
        $process = $this->start($version, $env);
        $process->wait();

        return $process;
    }

    /**
     * @param array<string, string> $env
     */
    private function start(string $version, array $env = []): Process
    {
        $process = new Process(['bash', $this->site.'/Update.sh', '-v', $version], $this->site, $this->environment($env));
        $process->setTimeout(120);
        $process->start();

        return $process;
    }

    /**
     * @param array<string, string> $env
     *
     * @return array<string, string|false>
     */
    private function environment(array $env = []): array
    {
        return $env + [
            // The stand-ins first; then the PHP that runs this test.
            'PATH' => implode(':', [$this->root.'/bin', dirname(\PHP_BINARY), '/usr/local/bin', '/usr/bin', '/bin']),
            'HOME' => $this->root.'/home',
            'STUB_STATE' => $this->state,
            'STUB_FAIL' => '',
            'STUB_WAIT' => '',
            'STUB_BACKUP' => '',
            'UPDATE_WITHOUT_DB_BACKUP' => false,
            'SUDO_USER' => false,
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
            'GIT_AUTHOR_NAME' => 'Test',
            'GIT_AUTHOR_EMAIL' => 'test@example.test',
            'GIT_COMMITTER_NAME' => 'Test',
            'GIT_COMMITTER_EMAIL' => 'test@example.test',
        ];
    }

    private function assertInstalled(string $release): void
    {
        self::assertSame($release, trim((string) file_get_contents($this->site.'/vendor/release')), 'vendor/');
        self::assertSame($release, trim((string) file_get_contents($this->site.'/public/build/app.js')), 'public/build/');
        self::assertStringContainsString($release, (string) file_get_contents($this->site.'/.env.local.php'), '.env.local.php');
        self::assertSame($release, trim((string) file_get_contents($this->site.'/var/cache/prod/release')), 'var/cache/prod');
    }

    /**
     * Every file of the install with its content, apart from the log and the
     * lock the script may always write.
     *
     * @return array<string, string>
     */
    private function snapshot(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = substr($file->getPathname(), strlen($this->site) + 1);
            if (!$file->isFile() || str_starts_with($path, '.git/') || in_array($path, ['var/log/update.log', 'var/update.lock'], true)) {
                continue;
            }
            $files[$path] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function steps(Process $run): array
    {
        preg_match_all('/^__BL_PROGRESS__\|\d+\|([a-z]+)\|/m', $run->getOutput(), $matches);

        return $matches[1];
    }

    private function head(): string
    {
        return trim($this->git(['rev-parse', 'HEAD'], $this->site));
    }

    private function calls(): string
    {
        return (string) @file_get_contents($this->state.'/calls.log');
    }

    private function waitFor(string $file): void
    {
        $deadline = microtime(true) + 60;
        while (!is_file($file)) {
            if (microtime(true) > $deadline) {
                self::fail('Update.sh never reached the step the test waits for.');
            }
            usleep(20_000);
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function git(array $arguments, string $cwd): string
    {
        $process = new Process(['git', '-c', 'init.defaultBranch=main', '-c', 'advice.detachedHead=false', ...$arguments], $cwd, $this->environment());
        $process->mustRun();

        return $process->getOutput();
    }

    private function writeStandIns(): void
    {
        mkdir($this->root.'/bin', 0775, true);

        $this->executable($this->root.'/bin/composer', <<<'BASH'
            #!/usr/bin/env bash
            echo "composer $*" >>"$STUB_STATE/calls.log"
            case " $* " in
            	*" --dry-run "*)
            		if [[ "$STUB_FAIL" == *dry-run* ]]; then
            			echo "Your lock file does not contain a compatible set of packages. Please run composer update."
            			exit 2
            		fi
            		exit 0
            		;;
            esac
            case "$1" in
            	install)
            		mkdir -p vendor
            		cat release.txt >vendor/release
            		if [[ "$STUB_FAIL" == *composer* ]]; then
            			echo "composer install failed" >&2
            			exit 1
            		fi
            		;;
            	dump-env)
            		printf '<?php return ["release" => "%s"];\n' "$(cat release.txt)" >.env.local.php
            		;;
            esac
            exit 0
            BASH);

        $this->executable($this->root.'/bin/npm', <<<'BASH'
            #!/usr/bin/env bash
            echo "npm $*" >>"$STUB_STATE/calls.log"
            if [[ "$1 ${2:-}" == "run build" ]]; then
            	mkdir -p public/build
            	cat release.txt >public/build/app.js
            	if [[ "$STUB_WAIT" == *build* && ! -e "$STUB_STATE/continue" ]]; then
            		touch "$STUB_STATE/waiting"
            		until [[ -e "$STUB_STATE/continue" ]]; do sleep 0.05; done
            	fi
            	if [[ "$STUB_FAIL" == *build* ]]; then
            		echo "npm run build failed" >&2
            		exit 1
            	fi
            fi
            exit 0
            BASH);

        $this->executable($this->root.'/bin/node', "#!/usr/bin/env bash\necho v22.0.0\n");
    }

    private function buildRepository(): void
    {
        $project = dirname(__DIR__, 2);
        $work = $this->root.'/work';
        mkdir($work.'/bin', 0775, true);
        mkdir($work.'/src/Update', 0775, true);
        mkdir($work.'/src/Migrations', 0775, true);

        copy($project.'/Update.sh', $work.'/Update.sh');
        copy($project.'/bin/update-preflight.php', $work.'/bin/update-preflight.php');
        copy($project.'/src/Update/PlatformRequirements.php', $work.'/src/Update/PlatformRequirements.php');
        file_put_contents($work.'/.gitignore', "/vendor/\n/var/\n/public/build/\n/.env.local.php\n");
        file_put_contents($work.'/notes.txt', "notes\n");
        file_put_contents($work.'/composer.json', json_encode(['require' => ['php' => '>=8.1']]));
        file_put_contents($work.'/composer.lock', json_encode(['packages' => []]));
        file_put_contents($work.'/src/Migrations/Version20260101000000.php', "<?php\n");

        // Stands in for the Symfony console: records migrations, writes the
        // release it booted into the cache directory, and "dumps" the database.
        $this->executable($work.'/bin/console', <<<'PHP'
            #!/usr/bin/env php
            <?php
            $root = dirname(__DIR__);
            $state = getenv('STUB_STATE');
            $release = trim(file_get_contents($root.'/release.txt'));
            $fail = (string) getenv('STUB_FAIL');
            $command = $argv[1] ?? '';
            file_put_contents($state.'/calls.log', "console $command ($release)\n", FILE_APPEND);

            if ('app:database:backup' === $command) {
                $mode = (string) getenv('STUB_BACKUP');
                if ('none' === $mode) {
                    echo "None of the dump tools for this database is installed: mariadb-dump, mysqldump.\n";
                    exit(3);
                }
                if ('fail' === $mode) {
                    echo "The database backup failed. mariadb-dump failed (exit status 2): Access denied\n";
                    exit(1);
                }
                $file = $root.'/'.$argv[2].'.sql';
                @mkdir(dirname($file), 0700, true);
                file_put_contents($file, "-- dump taken by $release\n");
                echo 'Database backup written to '.$argv[2].".sql (1 kB).\n";
                exit(0);
            }

            if ('doctrine:migrations:migrate' === $command) {
                $cache = is_file($root.'/var/cache/prod/release') ? 'compiled cache of '.file_get_contents($root.'/var/cache/prod/release') : 'no compiled cache';
                file_put_contents($state.'/cache-at-migrate.log', "$release: $cache\n", FILE_APPEND);
                file_put_contents($state.'/migrations.log', $release."\n", FILE_APPEND);
                exit(str_contains($fail, 'migrate') ? 1 : 0);
            }

            if ('cache:clear' === $command) {
                if (str_contains($fail, 'cache:'.$release)) {
                    fwrite(STDERR, "cache:clear failed\n");
                    exit(1);
                }
                @mkdir($root.'/var/cache/prod', 0775, true);
                file_put_contents($root.'/var/cache/prod/release', $release);
            }
            PHP);

        $this->git(['init', '-q'], $work);
        $this->commits['1.0.0'] = $this->release($work, '1.0.0');

        file_put_contents($work.'/src/Migrations/Version20260102000000.php', "<?php\n");
        $this->commits['1.0.1'] = $this->release($work, '1.0.1');

        file_put_contents($work.'/composer.json', json_encode(['require' => ['php' => '>=8.1', 'ext-bikelog-missing' => '*']]));
        $this->commits['1.0.2'] = $this->release($work, '1.0.2');

        $this->git(['clone', '-q', '--bare', $work, $this->root.'/origin.git'], $this->root);
        $this->git(['clone', '-q', $this->root.'/origin.git', $this->site], $this->root);
        $this->git(['checkout', '-q', '--detach', '1.0.0'], $this->site);

        // The state a finished install of 1.0.0 leaves behind.
        mkdir($this->site.'/vendor');
        mkdir($this->site.'/public/build', 0775, true);
        mkdir($this->site.'/var/cache/prod', 0775, true);
        file_put_contents($this->site.'/vendor/release', '1.0.0');
        file_put_contents($this->site.'/public/build/app.js', '1.0.0');
        file_put_contents($this->site.'/.env.local.php', '<?php return ["release" => "1.0.0"];');
        file_put_contents($this->site.'/var/cache/prod/release', '1.0.0');
    }

    private function release(string $work, string $tag): string
    {
        file_put_contents($work.'/release.txt', $tag."\n");
        $this->git(['add', '-A'], $work);
        $this->git(['commit', '-q', '-m', 'Release '.$tag], $work);
        $this->git(['tag', '-a', $tag, '-m', $tag], $work);

        return trim($this->git(['rev-parse', 'HEAD'], $work));
    }

    private function executable(string $path, string $content): void
    {
        file_put_contents($path, $content);
        chmod($path, 0755);
    }
}
