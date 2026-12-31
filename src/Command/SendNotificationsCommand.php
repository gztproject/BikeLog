<?php

namespace App\Command;

use App\Entity\User\User;
use App\Notification\MailSetup;
use App\Notification\NotificationMailer;
use App\Notification\NotificationRunner;
use App\Repository\User\UserRepository;
use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\RequestContext;

/**
 * The daily email round, meant for cron:
 *
 *     php bin/console app:notifications:send --env=prod
 *
 * It sends each user who asked for it one email about what became due soon or
 * overdue, the overview of the month before in the first days of a month, and
 * the overview of the year before in January. Running it more than once a day
 * sends nothing twice.
 */
#[AsCommand(name: 'app:notifications:send', description: 'Sends the reminder emails and the monthly and yearly overviews that are due.')]
final class SendNotificationsCommand extends Command
{
    /** MAILER_DSN is still the transport that delivers nothing. */
    public const EXIT_NOT_CONFIGURED = 2;

    public function __construct(
        private readonly NotificationRunner $runner,
        private readonly NotificationMailer $mailer,
        private readonly MailSetup $setup,
        private readonly UserRepository $users,
        private readonly LockFactory $lockFactory,
        private readonly RequestContext $address,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Say what would be sent; send and record nothing.')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Only this user, by username.')
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'Judge as if today were this day (YYYY-MM-DD).')
            ->addOption('test', null, InputOption::VALUE_REQUIRED, 'Send only a test message to this user, by username, whatever their settings.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');

        if ($input->getOption('test') !== null) {
            return $this->test((string) $input->getOption('test'), $output);
        }

        $today = new DateTimeImmutable('today');
        if ($input->getOption('date') !== null) {
            $given = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $input->getOption('date'));
            if ($given === false || $given->format('Y-m-d') !== $input->getOption('date')) {
                $output->writeln('The date must be written as YYYY-MM-DD.');

                return Command::INVALID;
            }
            $today = $given;
        }

        $only = null;
        if ($input->getOption('user') !== null) {
            $only = $this->find((string) $input->getOption('user'), $output);
            if ($only === null) {
                return Command::INVALID;
            }
        }

        if (! $dryRun && ! $this->setup->isConfigured()) {
            $output->writeln($this->notConfigured());

            return self::EXIT_NOT_CONFIGURED;
        }

        // Two runs at once would each see the same things as not yet sent.
        $lock = $this->lockFactory->createLock('notifications-send', null);
        if (! $dryRun && ! $lock->acquire()) {
            $output->writeln('Another run is sending notifications right now; this one did nothing.');

            return Command::SUCCESS;
        }

        try {
            $report = $this->runner->run($today, $dryRun, $only);
        } finally {
            if ($lock->isAcquired()) {
                $lock->release();
            }
        }

        foreach ($report->lines as $line) {
            $output->writeln($line);
        }

        if ($dryRun) {
            $output->writeln(sprintf('Dry run for %s: %d email(s) would be sent. Nothing was sent or recorded.', $today->format('Y-m-d'), $report->planned));
            if ($report->planned > 0) {
                $this->noteLocalLinks($output);
            }

            return Command::SUCCESS;
        }

        if ($report->sent === 0 && $report->failed === 0) {
            $output->writeln('Nothing to send.');
        } else {
            $output->writeln(sprintf('%d email(s) sent, %d failed.', $report->sent, $report->failed));
        }
        if ($report->sent > 0) {
            $this->noteLocalLinks($output);
        }

        return $report->failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private function test(string $username, OutputInterface $output): int
    {
        $user = $this->find($username, $output);
        if ($user === null) {
            return Command::INVALID;
        }

        if (! $this->setup->isConfigured()) {
            $output->writeln($this->notConfigured());

            return self::EXIT_NOT_CONFIGURED;
        }

        try {
            $this->mailer->sendTest($user);
        } catch (\Throwable $e) {
            $output->writeln(sprintf('The test email to %s could not be sent. %s', $user->getEmail(), $e->getMessage()));

            return Command::FAILURE;
        }

        $output->writeln(sprintf('Test email sent to %s.', $user->getEmail()));
        $this->noteLocalLinks($output);

        return Command::SUCCESS;
    }

    private function find(string $username, OutputInterface $output): ?User
    {
        $user = $this->users->findOneBy(['username' => $username]);
        if (! $user instanceof User) {
            $output->writeln(sprintf('There is no user "%s".', $username));

            return null;
        }

        return $user;
    }

    /**
     * The links in an email are built from DEFAULT_URI, which ships as
     * http://localhost: fine on a developer's machine, a dead link in a mailbox.
     */
    private function noteLocalLinks(OutputInterface $output): void
    {
        if (in_array($this->address->getHost(), ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            $output->writeln(sprintf(
                'Note: the links in the emails start with %s://%s, which only works on this machine. Set DEFAULT_URI in .env.local to the address of this BikeLog.',
                $this->address->getScheme(),
                $this->address->getHost()
            ));
        }
    }

    private function notConfigured(): string
    {
        return 'Email is not set up on this server: MAILER_DSN is still "null://null", which delivers nothing. Nothing was sent. Set MAILER_DSN in .env.local; the README says how.';
    }
}
