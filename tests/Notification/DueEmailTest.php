<?php

namespace App\Tests\Notification;

use App\Entity\User\User;
use App\Notification\DueNotices;
use App\Notification\MailSetup;
use App\Notification\NotificationMailer;
use App\Notification\NotificationRunner;
use App\Repository\Notification\SentNotificationRepository;
use App\Repository\User\UserRepository;
use App\Catalogue\LocalizedCatalogue;
use App\Due\DueList;
use App\Notification\OverviewBuilder;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The reminder email: who gets it, when, and that nobody gets it twice.
 */
class DueEmailTest extends NotificationTestCase
{
    public function testAReminderIsAnnouncedOnceWhenItBecomesDueSoonAndOnceWhenOverdue(): void
    {
        $this->settings('rider', true);
        $this->addReminder($this->vehicle('rider', 'Berlingo'), 'Registration', 'today +20 days');

        $run = $this->send();

        self::assertSame(0, $run->getStatusCode(), $run->getDisplay());
        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertSame('BikeLog: Registration (Berlingo) – Due soon', $mails[0]->getSubject());
        self::assertSame('rider@example.test', $mails[0]->getTo()[0]->getAddress());
        self::assertSame('bikelog@example.test', $mails[0]->getFrom()[0]->getAddress());
        self::assertStringContainsString('Due in 20 days', (string) $mails[0]->getTextBody());
        // The date the Slovenian way, 31. 12. 2026, in an English email as well.
        $due = (new \DateTimeImmutable('today +20 days'))->format('j. n. Y');
        self::assertStringContainsString('(due on '.$due.')', (string) $mails[0]->getTextBody());
        self::assertStringContainsString($due, (string) $mails[0]->getHtmlBody());
        self::assertStringNotContainsString((new \DateTimeImmutable('today +20 days'))->format('F'), (string) $mails[0]->getTextBody());
        self::assertStringContainsString('Registration', (string) $mails[0]->getHtmlBody());
        self::assertStringContainsString('1 email(s) sent, 0 failed.', $run->getDisplay());

        // The same day again, and every day while it stays due soon: nothing.
        self::assertStringContainsString('Nothing to send.', $this->send()->getDisplay());
        $this->send(['--date' => self::day('today +19 days')]);
        self::assertCount(0, $this->mails());

        $this->send(['--date' => self::day('today +21 days')]);
        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertSame('BikeLog: Registration (Berlingo) – Overdue', $mails[0]->getSubject());
        self::assertStringContainsString('Overdue by 1 days', (string) $mails[0]->getTextBody());

        $this->send(['--date' => self::day('today +40 days')]);
        self::assertCount(0, $this->mails(), 'It stays overdue: no third email.');
    }

    public function testDoingItStartsTheNextCycleWhichIsAnnouncedAgain(): void
    {
        $this->settings('rider', true);
        $reminder = $this->addReminder($this->vehicle('rider', 'Berlingo'), 'Insurance', 'today +10 days', null, 12);

        $this->send();
        self::assertCount(1, $this->mails());

        $this->done($reminder, 'today', 120.0, 'today +375 days');
        $this->send(['--date' => self::day('today +300 days')]);
        self::assertCount(0, $this->mails(), 'The next date is still far away.');

        $this->send(['--date' => self::day('today +360 days')]);
        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertStringContainsString('Due in 15 days', (string) $mails[0]->getTextBody());
    }

    public function testATaskOfTheServicePlanIsAnnouncedLikeAReminder(): void
    {
        $this->settings('rider', true);
        $model = $this->addModel('Tracer');
        $this->addModelLine($model, $this->addTask('Change engine oil'), 1000);
        $bike = $this->vehicle('rider', 'Tracer', $model);
        $this->refuel($bike, self::day('today -3 days'), 10950, 10, 15);

        $this->send();

        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertSame('BikeLog: Change engine oil (Tracer) – Due soon', $mails[0]->getSubject());
        self::assertMatchesRegularExpression('/Due in 50 km \(due at 11,000 km\)/', (string) $mails[0]->getTextBody());

        $this->send();
        self::assertCount(0, $this->mails());

        // Past the mark it is overdue, which is said once more.
        $this->refuel($bike, self::day('today -1 day'), 11200, 12, 18);
        $this->send();
        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertStringContainsString('Overdue by 200 km', (string) $mails[0]->getTextBody());
    }

    public function testSeveralItemsShareOneEmailWithTheOverdueOnesFirstAndOnlyTheOwnersOwn(): void
    {
        $this->settings('rider', true);
        $this->settings('other-rider', true);
        $bike = $this->vehicle('rider', 'Berlingo');
        $this->addReminder($bike, 'Vignette', 'today +5 days');
        $this->addReminder($bike, 'Inspection', 'today -3 days');
        $this->addReminder($bike, 'Far away', 'today +200 days');
        $this->addReminder($this->vehicle('other-rider', 'Vespa'), 'Their insurance', 'today -1 day');

        $this->send();

        $mails = $this->mails();
        self::assertCount(2, $mails);
        $byAddress = [];
        foreach ($mails as $mail) {
            $byAddress[$mail->getTo()[0]->getAddress()] = $mail;
        }

        $mine = $byAddress['rider@example.test'];
        self::assertSame('BikeLog: 2 things need attention', $mine->getSubject());
        $html = (string) $mine->getHtmlBody();
        self::assertLessThan(strpos($html, 'Vignette'), strpos($html, 'Inspection'), 'Overdue comes before due soon.');
        self::assertStringNotContainsString('Far away', $html);
        self::assertStringNotContainsString('Their insurance', $html);
        self::assertStringNotContainsString('Vespa', (string) $mine->getTextBody());

        self::assertSame('BikeLog: Their insurance (Vespa) – Overdue', $byAddress['other-rider@example.test']->getSubject());
    }

    public function testOnlyActiveUsersWhoAskedForItGetMail(): void
    {
        // rider never switched it on; other-rider did but the account is no longer active.
        $this->addReminder($this->vehicle('rider', 'Berlingo'), 'Registration', 'today -1 day');
        $this->addReminder($this->vehicle('other-rider', 'Vespa'), 'Insurance', 'today -1 day');
        $inactive = $this->settings('other-rider', true);
        $active = new \ReflectionProperty(User::class, 'isActive');
        $active->setValue($inactive, false);
        $this->entityManager()->flush();

        $run = $this->send();

        self::assertSame(0, $run->getStatusCode(), $run->getDisplay());
        self::assertCount(0, $this->mails());
        self::assertStringContainsString('Nothing to send.', $run->getDisplay());
        self::assertSame([], $this->recorded('rider'));
    }

    public function testTheEmailIsWrittenInTheLanguageItsReaderChose(): void
    {
        $this->settings('rider', true, false, false, 'sl');
        $this->settings('other-rider', true, false, false, 'en');
        $bike = $this->vehicle('rider', 'Berlingo');
        $this->addReminder($bike, 'Registracija', 'today +20 days');
        $this->addReminder($this->vehicle('other-rider', 'Vespa'), 'Insurance', 'today +20 days');

        $this->send();

        $mails = $this->mails();
        self::assertCount(2, $mails);
        // One after the other in the same run, each in its own language.
        self::assertSame('BikeLog: Insurance (Vespa) – Due soon', $mails[0]->getSubject());
        self::assertStringContainsString('Due in 20 days', (string) $mails[0]->getTextBody());
        $mails = [$mails[1]];
        self::assertSame('BikeLog: Registracija (Berlingo) – Kmalu zapade', $mails[0]->getSubject());
        self::assertStringContainsString('Zapade čez 20 dni', (string) $mails[0]->getTextBody());
        self::assertStringContainsString('<html lang="sl">', (string) $mails[0]->getHtmlBody());
        self::assertStringContainsString('Odpri BikeLog', (string) $mails[0]->getHtmlBody());

        // Four forms in Slovenian: one, two, three or four, and five or more.
        $this->addReminder($bike, 'Vinjeta', 'today +3 days');
        $this->addReminder($bike, 'Zavarovanje', 'today +4 days');
        $this->send(['--user' => 'rider']);
        self::assertSame('BikeLog: 2 zadevi potrebujeta pozornost', $this->mails()[0]->getSubject());
        foreach (['Tehnični', 'Gume', 'Olje'] as $title) {
            $this->addReminder($bike, $title, 'today +5 days');
        }
        $this->send(['--user' => 'rider']);
        self::assertSame('BikeLog: 3 zadeve potrebujejo pozornost', $this->mails()[0]->getSubject());
    }

    public function testAUserWhoChoseNoLanguageGetsTheOneOfTheInstallation(): void
    {
        $this->settings('rider', true, false, false, null);
        $this->addReminder($this->vehicle('rider', 'Berlingo'), 'Registracija', 'today +20 days');

        $this->send();

        self::assertSame('BikeLog: Registracija (Berlingo) – Kmalu zapade', $this->mails()[0]->getSubject());
    }

    public function testEveryLinkInTheEmailLeadsToThisBikeLog(): void
    {
        $this->settings('rider', true);
        $this->addReminder($this->vehicle('rider', 'Berlingo'), 'Registration', 'today +20 days');

        $this->send();

        $mail = $this->mails()[0];
        preg_match_all('/href="([^"]+)"/', (string) $mail->getHtmlBody(), $found);
        self::assertSame(['http://localhost/dashboard', 'http://localhost/dashboard/notifications'], $found[1]);
        self::assertStringContainsString('http://localhost/dashboard/notifications', (string) $mail->getTextBody());
    }

    public function testADryRunSaysWhatWouldGoOutAndSendsAndRecordsNothing(): void
    {
        $this->settings('rider', true);
        $this->addReminder($this->vehicle('rider', 'Berlingo'), 'Registration', 'today +20 days');

        $run = $this->send(['--dry-run' => true]);

        self::assertSame(0, $run->getStatusCode(), $run->getDisplay());
        self::assertStringContainsString('Would send: reminder email to rider@example.test (1 due).', $run->getDisplay());
        self::assertStringContainsString('1 email(s) would be sent', $run->getDisplay());
        self::assertCount(0, $this->mails());
        self::assertSame([], $this->recorded('rider'));

        // So the real run still has it to send.
        $this->send();
        self::assertCount(1, $this->mails());
    }

    public function testNothingIsSentOrRecordedWhileEmailIsNotSetUpOnTheServer(): void
    {
        $this->settings('rider', true);
        $this->addReminder($this->vehicle('rider', 'Berlingo'), 'Registration', 'today +20 days');
        static::getContainer()->set(MailSetup::class, new MailSetup('null://null', 'BikeLog <bikelog@example.test>'));

        $run = $this->send();

        self::assertSame(2, $run->getStatusCode(), $run->getDisplay());
        self::assertStringContainsString('MAILER_DSN', $run->getDisplay());
        self::assertStringContainsString('Nothing was sent', $run->getDisplay());
        self::assertCount(0, $this->mails());
        self::assertSame([], $this->recorded('rider'), 'Or the reminder would count as told and never be sent.');
    }

    public function testAMessageThatCouldNotBeSentIsNotRecordedAndGoesOutOnTheNextRun(): void
    {
        $this->settings('rider', true);
        $this->settings('other-rider', true);
        $this->addReminder($this->vehicle('rider', 'Berlingo'), 'Registration', 'today +20 days');
        $this->addReminder($this->vehicle('other-rider', 'Vespa'), 'Insurance', 'today +20 days');

        // A mail server that refuses the first message it is given.
        $refusing = new class implements MailerInterface {
            public int $asked = 0;

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                if (1 === ++$this->asked) {
                    throw new TransportException('Connection refused.');
                }
            }
        };
        $container = static::getContainer();
        $runner = new NotificationRunner(
            $container->get(UserRepository::class),
            $container->get(DueNotices::class),
            $container->get(DueList::class),
            $container->get(OverviewBuilder::class),
            new NotificationMailer($refusing, $container->get(MailSetup::class), $container->get(LocaleSwitcher::class), $container->get('translator'), $container->get(LocalizedCatalogue::class), 'en'),
            $container->get(SentNotificationRepository::class),
            $this->entityManager(),
            new NullLogger(),
        );

        $report = $runner->run(new \DateTimeImmutable('today'));

        self::assertSame(1, $report->failed);
        self::assertSame(1, $report->sent, 'One refused message does not stop the others.');
        self::assertStringContainsString('Failed: reminder email to other-rider@example.test (1 due). Connection refused.', implode("\n", $report->lines));
        self::assertSame([], $this->recorded('other-rider'));
        self::assertCount(1, $this->recorded('rider'));

        $this->send();
        $mails = $this->mails();
        self::assertCount(1, $mails, 'Only the one that did not leave is sent now.');
        self::assertSame('other-rider@example.test', $mails[0]->getTo()[0]->getAddress());
    }

    public function testATestMessageGoesToOneUserWhateverTheirSettings(): void
    {
        // Every kind of email is off; only the language is chosen.
        $this->settings('rider', false, false, false, 'en');

        $run = $this->send(['--test' => 'rider']);

        self::assertSame(0, $run->getStatusCode(), $run->getDisplay());
        self::assertStringContainsString('Test email sent to rider@example.test.', $run->getDisplay());
        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertSame('BikeLog: test email', $mails[0]->getSubject());
        self::assertSame([], $this->recorded('rider'));

        $unknown = $this->send(['--test' => 'nobody']);
        self::assertSame(2, $unknown->getStatusCode());
        self::assertStringContainsString('There is no user "nobody".', $unknown->getDisplay());
    }

    public function testTheRunCanBeLimitedToOneUserAndRefusesADateItCannotRead(): void
    {
        $this->settings('rider', true);
        $this->settings('other-rider', true);
        $this->addReminder($this->vehicle('rider', 'Berlingo'), 'Registration', 'today +20 days');
        $this->addReminder($this->vehicle('other-rider', 'Vespa'), 'Insurance', 'today +20 days');

        $this->send(['--user' => 'other-rider']);
        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertSame('other-rider@example.test', $mails[0]->getTo()[0]->getAddress());

        $bad = $this->send(['--date' => '31.12.2026']);
        self::assertSame(2, $bad->getStatusCode());
        self::assertStringContainsString('YYYY-MM-DD', $bad->getDisplay());
        self::assertCount(0, $this->mails());
    }

    public function testLinksThatOnlyWorkOnTheServerItselfArePointedOut(): void
    {
        $this->settings('rider', true);
        $this->addReminder($this->vehicle('rider', 'Berlingo'), 'Registration', 'today +20 days');
        $note = 'the links in the emails start with http://localhost';

        // The address the application ships with.
        $planned = $this->send(['--dry-run' => true]);
        self::assertStringContainsString($note, $planned->getDisplay());
        self::assertStringContainsString('DEFAULT_URI', $planned->getDisplay());

        $sent = $this->send();
        self::assertStringContainsString($note, $sent->getDisplay());
        self::assertStringContainsString('http://localhost/dashboard', $this->mails()[0]->getTextBody());

        // A run that sends nothing has no links to warn about.
        self::assertStringNotContainsString($note, $this->send()->getDisplay());

        // Once the address of the install is set, there is nothing to point out.
        static::getContainer()->get('router.request_context')->setHost('bikelog.example.test')->setScheme('https');
        $test = $this->send(['--test' => 'rider']);
        self::assertStringContainsString('Test email sent', $test->getDisplay());
        self::assertStringNotContainsString('Note:', $test->getDisplay());
        self::assertStringContainsString('https://bikelog.example.test/dashboard', $this->mails()[0]->getTextBody());
    }
}
