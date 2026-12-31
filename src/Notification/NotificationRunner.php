<?php

namespace App\Notification;

use App\Due\DueList;
use App\Entity\Notification\SentNotification;
use App\Entity\User\User;
use App\Repository\Notification\SentNotificationRepository;
use App\Repository\User\UserRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The daily round: tells every user who asked for it what became due, and at
 * the start of a month or year sends the overview of the one before.
 *
 * Nothing is sent twice: what was sent is recorded right after it left, and a
 * message that could not be sent is tried again on the next run.
 */
class NotificationRunner
{
    /** The monthly overview goes out on the first run in these first days of a month. */
    public const MONTHLY_WINDOW_DAYS = 7;

    /** How many of the next items an overview lists under "coming up". */
    public const COMING_UP = 5;

    public function __construct(
        private readonly UserRepository $users,
        private readonly DueNotices $dueNotices,
        private readonly DueList $dueList,
        private readonly OverviewBuilder $overviews,
        private readonly NotificationMailer $mailer,
        private readonly SentNotificationRepository $sent,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     *
     * @param DateTimeImmutable $today the day to judge from
     * @param bool $dryRun say what would be sent, send and record nothing
     * @param User|null $only one user instead of everyone
     */
    public function run(DateTimeImmutable $today, bool $dryRun = false, ?User $only = null): RunReport
    {
        $today = new DateTimeImmutable($today->format('Y-m-d'));
        $report = new RunReport();

        foreach ($only !== null ? [$only] : $this->users->findBy(['isActive' => true], ['username' => 'ASC']) as $user) {
            if (! $user->getIsActive() || ! $user->wantsAnyEmail() || trim((string) $user->getEmail()) === '') {
                continue;
            }

            $this->due($user, $today, $dryRun, $report);
            $this->monthly($user, $today, $dryRun, $report);
            $this->yearly($user, $today, $dryRun, $report);
        }

        return $report;
    }

    private function due(User $user, DateTimeImmutable $today, bool $dryRun, RunReport $report): void
    {
        if (! $user->wantsEmailReminders()) {
            return;
        }

        $pending = $this->dueNotices->pending($user, $today);
        if ($pending === []) {
            return;
        }

        $what = sprintf('reminder email to %s (%d due)', $user->getEmail(), count($pending));
        $this->deliver(
            $user,
            SentNotification::KIND_DUE,
            array_keys($pending),
            $what,
            fn () => $this->mailer->sendDue($user, $pending, $today),
            $dryRun,
            $report
        );
    }

    private function monthly(User $user, DateTimeImmutable $today, bool $dryRun, RunReport $report): void
    {
        if (! $user->wantsMonthlyOverview() || (int) $today->format('j') > self::MONTHLY_WINDOW_DAYS) {
            return;
        }

        $month = (new DateTimeImmutable($today->format('Y-m-01')))->modify('-1 month');
        $reference = $month->format('Y-m');
        if ($this->sent->wasSent($user, SentNotification::KIND_MONTHLY, $reference)) {
            return;
        }

        $overview = $this->overviews->month($user, $month);
        if (! $overview->hasActivity()) {
            return;
        }

        $this->overview($user, $overview, SentNotification::KIND_MONTHLY, $reference, sprintf('overview of %s to %s', $reference, $user->getEmail()), $today, $dryRun, $report);
    }

    private function yearly(User $user, DateTimeImmutable $today, bool $dryRun, RunReport $report): void
    {
        if (! $user->wantsYearlyOverview() || (int) $today->format('n') !== 1) {
            return;
        }

        $year = (int) $today->format('Y') - 1;
        $reference = (string) $year;
        if ($this->sent->wasSent($user, SentNotification::KIND_YEARLY, $reference)) {
            return;
        }

        $overview = $this->overviews->year($user, $year);
        if (! $overview->hasActivity()) {
            return;
        }

        $this->overview($user, $overview, SentNotification::KIND_YEARLY, $reference, sprintf('overview of %s to %s', $reference, $user->getEmail()), $today, $dryRun, $report);
    }

    private function overview(User $user, Overview $overview, string $kind, string $reference, string $what, DateTimeImmutable $today, bool $dryRun, RunReport $report): void
    {
        $items = $this->dueList->forOwner($user, $today);

        $this->deliver(
            $user,
            $kind,
            [$reference],
            $what,
            fn () => $this->mailer->sendOverview(
                $user,
                $overview,
                $kind,
                $this->dueList->needingAttention($items),
                $this->dueList->comingUp($items, self::COMING_UP),
                $today
            ),
            $dryRun,
            $report
        );
    }

    /**
     *
     * @param string[] $references what to record once the message has left
     * @param callable(): void $send
     */
    private function deliver(User $user, string $kind, array $references, string $what, callable $send, bool $dryRun, RunReport $report): void
    {
        if ($dryRun) {
            $report->planned++;
            $report->add('Would send: '.$what.'.');

            return;
        }

        try {
            $send();
        } catch (\Throwable $e) {
            // The next run tries again: nothing is recorded for a message that did not leave.
            $report->failed++;
            $report->add(sprintf('Failed: %s. %s', $what, $e->getMessage()));
            $this->logger->error('A notification could not be sent.', ['user' => $user->getUsername(), 'kind' => $kind, 'exception' => $e]);

            return;
        }

        foreach ($references as $reference) {
            $this->entityManager->persist(new SentNotification($user, $kind, $reference));
        }
        $this->entityManager->flush();

        $report->sent++;
        $report->add('Sent: '.$what.'.');
    }
}
