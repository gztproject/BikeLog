<?php

namespace App\Tests\Notification;

use App\Catalogue\LocalizedCatalogue;
use App\Notification\MailAttempt;
use App\Notification\MailFailure;
use App\Notification\MailSetup;
use App\Notification\NotificationMailer;
use App\Notification\TestEmail;
use App\Tests\Support\CatalogueWebTestCase;
use Psr\Log\AbstractLogger;
use Symfony\Bridge\Twig\Mime\BodyRenderer;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\EventListener\MessageListener;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Process\Process;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The test email, sent for real to a mail server on this machine (tests/Support/fake-smtp.php).
 */
final class TestEmailTest extends CatalogueWebTestCase
{
    private const PASSWORD = 'placeholder-post-1A!';

    private ?Process $server = null;
    /** @var list<string> */
    private array $log = [];

    protected function tearDown(): void
    {
        $this->server?->stop(0);
        parent::tearDown();
    }

    public function testItReachesTheMailServer(): void
    {
        self::assertNull($this->send('accept'));

        $this->server->wait();
        $heard = $this->server->getOutput();
        self::assertStringContainsString('RCPT TO:<rider@example.test>', $heard);
        self::assertStringContainsString('MAIL FROM:<bikelog@example.test>', $heard);
        self::assertSame(1, substr_count($heard, 'RCPT TO:'));
        self::assertSame([], $this->log);
    }

    /**
     * @dataProvider failures
     */
    public function testItFindsOutWhyItDidNotLeave(string $server, string $reason, string $detail): void
    {
        $failure = $this->send($server);

        self::assertInstanceOf(MailFailure::class, $failure);
        self::assertSame($reason, $failure->reason, $failure->detail);
        self::assertStringContainsString($detail, $failure->detail);
        self::assertCount(1, $this->log);
        foreach ([$failure->detail, ...$this->log] as $text) {
            self::assertStringNotContainsString('rider-post', $text);
            self::assertStringNotContainsString(self::PASSWORD, $text);
        }
    }

    public function failures(): iterable
    {
        yield 'the password is wrong' => ['login', MailFailure::LOGIN, '535'];
        yield 'the sender is not allowed' => ['sender', MailFailure::REFUSED, 'Sender address rejected: not owned by …'];
        yield 'it hangs up' => ['silent', MailFailure::UNREACHABLE, ''];
        yield 'nobody is there' => ['nobody', MailFailure::UNREACHABLE, 'Connection refused'];
        yield 'nobody is there, asked securely' => ['nobody, ssl', MailFailure::UNREACHABLE, 'Connection refused'];
        yield 'it does not speak TLS' => ['plain, ssl', MailFailure::SECURE, ''];
        yield 'the sender is no address' => ['accept, no sender', MailFailure::ADDRESS, ''];
    }

    public function testTheWaitIsShortAndOnlyForThisMessage(): void
    {
        $before = ini_set('default_socket_timeout', '47');
        try {
            $this->send('login');
            self::assertStringContainsString('waited at most 15', $this->log[0]);
            self::assertSame('47', ini_get('default_socket_timeout'));
        } finally {
            ini_set('default_socket_timeout', $before);
        }
    }

    /**
     * @dataProvider secrets
     */
    public function testNothingOfTheSignInIsRepeated(string $dsn, string $text, string $shown): void
    {
        self::assertSame($shown, (new MailSetup($dsn, 'BikeLog <bikelog@example.test>'))->withoutSecrets($text));
    }

    public function secrets(): iterable
    {
        yield 'written in the address' => ['smtp://post%40example.test:p%23ss-word@mail.test:587', 'post@example.test p#ss-word p%23ss-word '.base64_encode('p#ss-word'), '… … … …'];
        yield 'the whole address' => ['smtp://post:word@mail.test', 'Cannot use smtp://post:word@mail.test', 'Cannot use …'];
        yield 'more than one server' => ['failover(smtp://one:first@a.test smtp://two:second@b.test)', 'one first two second', '… … … …'];
        yield 'a key' => ['mailgun+api://key-123:example.test@default', 'Forbidden: key-123', 'Forbidden: …'];
        yield 'no sign-in' => ['smtp://localhost:25', 'Connection to localhost:25 refused', 'Connection to localhost:25 refused'];
    }

    private function send(string $mode): ?MailFailure
    {
        [$server, $how] = explode(', ', $mode) + [1 => ''];
        $port = 1;
        if ($server !== 'nobody') {
            $this->server = new Process([\PHP_BINARY, dirname(__DIR__).'/Support/fake-smtp.php', $server]);
            $this->server->start();
            $this->server->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
            $port = (int) $this->server->getOutput();
            self::assertGreaterThan(0, $port);
        }

        $dsn = sprintf('%s://rider-post:%s@127.0.0.1:%d', $how === 'ssl' ? 'smtps' : 'smtp', rawurlencode(self::PASSWORD), $port);
        $setup = new MailSetup($dsn, $how === 'no sender' ? 'BikeLog <bikelog>' : 'BikeLog <bikelog@example.test>');
        $container = static::getContainer();
        $events = new EventDispatcher();
        $events->addSubscriber(new MessageListener(null, new BodyRenderer($container->get('twig'))));
        $mailer = new NotificationMailer(new Mailer(Transport::fromDsn($dsn, $events), null, $events), $setup, $container->get(LocaleSwitcher::class), $container->get('translator'), $container->get(LocalizedCatalogue::class), 'en');
        $logger = new class($this->log) extends AbstractLogger {
            public function __construct(private array &$lines)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $message.' '.json_encode($context, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE).' waited at most '.ini_get('default_socket_timeout');
            }
        };

        return (new TestEmail($mailer, new MailAttempt($setup, $logger)))->sendTo($this->user('rider'));
    }
}
