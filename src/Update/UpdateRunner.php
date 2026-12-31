<?php

namespace App\Update;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * Starts Update.sh for the web page and turns what it prints into events. A
 * class of its own so a test can stand in for the part that starts the script.
 */
class UpdateRunner
{
    public function __construct(
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function isAllowed(): bool
    {
        return 'prod' === $this->environment;
    }

    public function createProcess(string $version): Process
    {
        $process = new Process(['bash', $this->projectDir.'/Update.sh', '-v', $version], $this->projectDir);
        $process->setTimeout(null);

        return $process;
    }

    /**
     * Runs the script to its end and hands every event to $emit: one "meta",
     * then "progress" and "output" as the script works, and last either
     * "complete" or "failed" with what the script said about how it ended.
     *
     * @param callable(array<string, mixed>): void $emit
     */
    public function stream(Process $process, string $currentVersion, string $targetVersion, callable $emit): void
    {
        $emit([
            'type' => 'meta',
            'currentVersion' => $currentVersion,
            'targetVersion' => $targetVersion,
        ]);

        $buffers = [
            Process::OUT => '',
            Process::ERR => '',
        ];

        // The script's last word on how the run ended: installed, stopped with
        // nothing changed, rolled back, or rollback incomplete.
        $result = null;
        $handle = static function (string $line, string $type) use ($emit, &$result): void {
            $event = UpdateScriptOutput::parseLine($line, Process::ERR === $type);
            if (null === $event) {
                return;
            }
            if ('result' === $event['type']) {
                $result = $event;

                return;
            }
            $emit($event);
        };

        $process->run(function (string $type, string $chunk) use (&$buffers, $handle): void {
            $buffers[$type] .= $chunk;

            while (false !== ($position = strpos($buffers[$type], "\n"))) {
                $line = rtrim(substr($buffers[$type], 0, $position), "\r");
                $buffers[$type] = substr($buffers[$type], $position + 1);
                $handle($line, $type);
            }
        });

        foreach ($buffers as $type => $buffer) {
            $handle(trim($buffer), $type);
        }

        if ($process->isSuccessful()) {
            $installed = UpdateScriptOutput::UPDATED === ($result['outcome'] ?? null) ? $result['detail'] : '';
            $emit([
                'type' => 'complete',
                'progress' => 100,
                'step' => 'done',
                'message' => 'Update completed.',
                'version' => '' !== $installed ? $installed : $targetVersion,
                'flags' => $result['flags'] ?? [],
            ]);

            return;
        }

        // A result that claims success cannot explain a failed run.
        if (UpdateScriptOutput::UPDATED === ($result['outcome'] ?? null)) {
            $result = null;
        }

        $emit([
            'type' => 'failed',
            'progress' => 100,
            'message' => sprintf('Update failed with exit code %s.', $process->getExitCode() ?? 'unknown'),
            'exitCode' => $process->getExitCode(),
            'outcome' => $result['outcome'] ?? null,
            'step' => $result['step'] ?? null,
            'flags' => $result['flags'] ?? [],
            'detail' => $result['detail'] ?? null,
        ]);
    }
}
