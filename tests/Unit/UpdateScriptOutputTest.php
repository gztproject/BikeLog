<?php

namespace App\Tests\Unit;

use App\Update\UpdateScriptOutput;
use PHPUnit\Framework\TestCase;

class UpdateScriptOutputTest extends TestCase
{
    public function testBlankLinesAreDropped(): void
    {
        self::assertNull(UpdateScriptOutput::parseLine(''));
        self::assertNull(UpdateScriptOutput::parseLine("  \t"));
    }

    public function testAProgressLineBecomesAProgressEvent(): void
    {
        self::assertSame(
            ['type' => 'progress', 'progress' => 60, 'step' => 'composer', 'message' => 'Installing PHP dependencies.'],
            UpdateScriptOutput::parseLine('__BL_PROGRESS__|60|composer|Installing PHP dependencies.'),
        );
    }

    public function testProgressIsKeptBetweenZeroAndOneHundredAndTheMessageMayContainBars(): void
    {
        $event = UpdateScriptOutput::parseLine('__BL_PROGRESS__|250|cache|a|b');

        self::assertSame(100, $event['progress']);
        self::assertSame('a|b', $event['message']);
    }

    public function testAMalformedProgressLineIsPlainOutput(): void
    {
        self::assertSame(
            ['type' => 'output', 'channel' => 'stdout', 'message' => '__BL_PROGRESS__|soon|composer|x'],
            UpdateScriptOutput::parseLine('__BL_PROGRESS__|soon|composer|x'),
        );
    }

    public function testAPreflightStopIsReportedAsUnchanged(): void
    {
        self::assertSame(
            [
                'type' => 'result',
                'outcome' => UpdateScriptOutput::UNCHANGED,
                'step' => 'preflight',
                'flags' => [],
                'detail' => 'This server cannot run 1.2.0. PHP extension "gd" is not loaded.',
            ],
            UpdateScriptOutput::parseLine('__BL_RESULT__|unchanged|preflight||This server cannot run 1.2.0. PHP extension "gd" is not loaded.'),
        );
    }

    public function testARollbackCarriesTheFailedStepAndWhatWasNotReverted(): void
    {
        $event = UpdateScriptOutput::parseLine('__BL_RESULT__|rolled_back|migrate|migrations,backup|Version1 | Version2', true);

        self::assertSame('result', $event['type']);
        self::assertSame(UpdateScriptOutput::ROLLED_BACK, $event['outcome']);
        self::assertSame('migrate', $event['step']);
        self::assertSame(['migrations', 'backup'], $event['flags']);
        self::assertSame('Version1 | Version2', $event['detail']);
    }

    public function testUnknownFlagsAndOddStepNamesAreDropped(): void
    {
        $event = UpdateScriptOutput::parseLine('__BL_RESULT__|rollback_failed|<b>x</b>|migrations,rm -rf,uploads|left over');

        self::assertSame(UpdateScriptOutput::ROLLBACK_FAILED, $event['outcome']);
        self::assertSame('', $event['step']);
        self::assertSame(['migrations'], $event['flags']);
    }

    public function testASuccessfulRunReportsTheInstalledVersion(): void
    {
        self::assertSame(
            ['type' => 'result', 'outcome' => UpdateScriptOutput::UPDATED, 'step' => 'done', 'flags' => ['backup'], 'detail' => '1.2.0'],
            UpdateScriptOutput::parseLine('__BL_RESULT__|updated|done|backup|1.2.0'),
        );
    }

    public function testARefusedSecondRunIsMarkedAsLocked(): void
    {
        $event = UpdateScriptOutput::parseLine('__BL_RESULT__|unchanged|requirements|locked|Another update is already running on this server.');

        self::assertSame(UpdateScriptOutput::UNCHANGED, $event['outcome']);
        self::assertSame(['locked'], $event['flags']);
    }

    public function testAnUnknownOutcomeIsPlainOutput(): void
    {
        $line = '__BL_RESULT__|exploded|cache||boom';

        self::assertSame(['type' => 'output', 'channel' => 'stdout', 'message' => $line], UpdateScriptOutput::parseLine($line));
    }

    public function testOtherLinesKeepTheirChannel(): void
    {
        self::assertSame(
            ['type' => 'output', 'channel' => 'stderr', 'message' => 'Missing command: node'],
            UpdateScriptOutput::parseLine('Missing command: node', true),
        );
        self::assertSame('stdout', UpdateScriptOutput::parseLine('Done.')['channel']);
    }
}
