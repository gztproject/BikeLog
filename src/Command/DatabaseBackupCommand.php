<?php

namespace App\Command;

use App\Update\DatabaseBackup;
use App\Update\DatabaseBackupUnavailable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/**
 * Update.sh runs this before it changes anything. The exit status tells it
 * what happened: 0 a dump was written, 3 this server cannot dump the database
 * (the update carries on without one), anything else the dump failed.
 */
#[AsCommand(name: 'app:database:backup', description: 'Dumps the database to a private file under var/.')]
final class DatabaseBackupCommand extends Command
{
    public const UNAVAILABLE = 3;

    public function __construct(
        private readonly DatabaseBackup $backup,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('prefix', InputArgument::OPTIONAL, 'Path of the dump without its file extension, inside var/.')
            ->addOption('keep', null, InputOption::VALUE_REQUIRED, 'Delete all but this many of the newest dumps in the same directory.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $var = Path::canonicalize($this->projectDir.'/var');
        $prefix = (string) ($input->getArgument('prefix') ?? '');
        if ('' === $prefix) {
            $prefix = 'var/update-backups/db-'.date('Ymd-His').'-manual';
        }
        $prefix = Path::makeAbsolute($prefix, $this->projectDir);

        if (!Path::isBasePath($var, $prefix) || $prefix === $var) {
            $output->writeln('The backup must be written inside var/.');

            return Command::FAILURE;
        }

        $keep = $input->getOption('keep');
        if (null !== $keep && (!ctype_digit((string) $keep) || (int) $keep < 1)) {
            $output->writeln('--keep takes a whole number of at least 1.');

            return Command::FAILURE;
        }

        try {
            $file = $this->backup->dump($prefix);
        } catch (DatabaseBackupUnavailable $exception) {
            $output->writeln($exception->getMessage());

            return self::UNAVAILABLE;
        } catch (\Throwable $exception) {
            $output->writeln('The database backup failed. '.$exception->getMessage());

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            'Database backup written to %s (%s kB).',
            Path::makeRelative($file, $this->projectDir),
            number_format(filesize($file) / 1024, 0, '.', ' ')
        ));

        if (null !== $keep) {
            foreach ($this->backup->prune(dirname($file), (int) $keep) as $deleted) {
                $output->writeln(sprintf('Removed the older backup %s.', Path::makeRelative($deleted, $this->projectDir)));
            }
        }

        return Command::SUCCESS;
    }
}
