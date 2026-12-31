<?php

namespace App\Tests\Unit;

use App\Update\UpdateRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * What the update page is told, given what a script printed and how it ended.
 * The scripts here are one-line stand-ins.
 */
class UpdateRunnerTest extends TestCase
{
    protected function setUp(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('The stand-in scripts need a POSIX shell.');
        }
    }

    public function testASuccessfulRunEndsWithTheVersionTheScriptReports(): void
    {
        $events = $this->events(<<<'SH'
            echo '__BL_PROGRESS__|10|requirements|Checking update requirements.'
            echo 'Using php /usr/bin/php'
            echo 'HEAD is now at 1234567' >&2
            echo '__BL_PROGRESS__|100|done|Update completed.'
            echo '__BL_RESULT__|updated|done|backup|1.2.0'
            SH);

        self::assertSame(['type' => 'meta', 'currentVersion' => '1.1.0', 'targetVersion' => '1.2.0-rc.1'], $events[0]);
        self::assertContains(['type' => 'progress', 'progress' => 10, 'step' => 'requirements', 'message' => 'Checking update requirements.'], $events);
        self::assertContains(['type' => 'output', 'channel' => 'stdout', 'message' => 'Using php /usr/bin/php'], $events);
        self::assertContains(['type' => 'output', 'channel' => 'stderr', 'message' => 'HEAD is now at 1234567'], $events);
        self::assertSame(
            ['type' => 'complete', 'progress' => 100, 'step' => 'done', 'message' => 'Update completed.', 'version' => '1.2.0', 'flags' => ['backup']],
            end($events),
        );
        $types = array_column($events, 'type');
        sort($types);
        self::assertSame(
            ['complete', 'meta', 'output', 'output', 'progress', 'progress'],
            $types,
            'The result line is not passed on: it ends up in the last event.',
        );
    }

    public function testASuccessfulRunWithoutAResultFallsBackToTheRequestedVersion(): void
    {
        $events = $this->events("echo 'Done.'");

        self::assertSame(
            ['type' => 'complete', 'progress' => 100, 'step' => 'done', 'message' => 'Update completed.', 'version' => '1.2.0-rc.1', 'flags' => []],
            end($events),
        );
    }

    public function testARolledBackRunSaysWhereItFailedAndWhatWasNotReverted(): void
    {
        $events = $this->events(<<<'SH'
            echo '__BL_PROGRESS__|90|migrate|Running database migrations.'
            echo 'migration failed' >&2
            echo '__BL_PROGRESS__|90|rollback|Update failed at step "migrate". Returning to 1.1.0.'
            echo '__BL_RESULT__|rolled_back|migrate|migrations,backup|Database migrations of 1.2.0 may have run and were NOT reverted: Version1.'
            exit 4
            SH);

        self::assertContains(
            ['type' => 'progress', 'progress' => 90, 'step' => 'rollback', 'message' => 'Update failed at step "migrate". Returning to 1.1.0.'],
            $events,
        );
        self::assertSame(
            [
                'type' => 'failed',
                'progress' => 100,
                'message' => 'Update failed with exit code 4.',
                'exitCode' => 4,
                'outcome' => 'rolled_back',
                'step' => 'migrate',
                'flags' => ['migrations', 'backup'],
                'detail' => 'Database migrations of 1.2.0 may have run and were NOT reverted: Version1.',
            ],
            end($events),
        );
    }

    public function testARefusedRunKeepsItsReasonEvenWithoutAFinalNewline(): void
    {
        $events = $this->events(<<<'SH'
            printf '%s' '__BL_RESULT__|unchanged|requirements|locked|Another update is already running on this server.'
            exit 3
            SH);

        $failed = end($events);
        self::assertSame('failed', $failed['type']);
        self::assertSame(3, $failed['exitCode']);
        self::assertSame('unchanged', $failed['outcome']);
        self::assertSame(['locked'], $failed['flags']);
        self::assertSame('Another update is already running on this server.', $failed['detail']);
    }

    public function testAScriptThatDiesWithoutAResultIsReportedAsFailedWithNothingMore(): void
    {
        $events = $this->events("echo 'half a line'; exit 137");

        self::assertSame(
            ['type' => 'failed', 'progress' => 100, 'message' => 'Update failed with exit code 137.', 'exitCode' => 137, 'outcome' => null, 'step' => null, 'flags' => [], 'detail' => null],
            end($events),
        );
    }

    public function testAResultThatClaimsSuccessDoesNotExplainAFailedRun(): void
    {
        $events = $this->events("echo '__BL_RESULT__|updated|done||1.2.0'; exit 1");

        $failed = end($events);
        self::assertSame('failed', $failed['type']);
        self::assertNull($failed['outcome']);
    }

    public function testUpdatesStartOnlyInProductionAndRunTheScriptOfThisInstall(): void
    {
        self::assertTrue((new UpdateRunner('prod', '/srv/bikelog'))->isAllowed());
        self::assertFalse((new UpdateRunner('dev', '/srv/bikelog'))->isAllowed());
        self::assertFalse((new UpdateRunner('test', '/srv/bikelog'))->isAllowed());

        $process = (new UpdateRunner('prod', '/srv/bikelog'))->createProcess('1.2.0');

        self::assertSame("'bash' '/srv/bikelog/Update.sh' '-v' '1.2.0'", $process->getCommandLine());
        self::assertSame('/srv/bikelog', $process->getWorkingDirectory());
        self::assertNull($process->getTimeout());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function events(string $script): array
    {
        $events = [];
        (new UpdateRunner('prod', sys_get_temp_dir()))->stream(
            new Process(['sh', '-c', $script]),
            '1.1.0',
            '1.2.0-rc.1',
            static function (array $event) use (&$events): void {
                $events[] = $event;
            },
        );

        return $events;
    }
}
