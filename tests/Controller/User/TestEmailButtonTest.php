<?php

namespace App\Tests\Controller\User;

use App\Catalogue\LocalizedCatalogue;
use App\Notification\MailSetup;
use App\Notification\NotificationMailer;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The button on the page of the email settings that sends a test email. No mail server is asked here.
 */
final class TestEmailButtonTest extends CatalogueWebTestCase
{
    private const PAGE = '/dashboard/notifications';
    private const URL = self::PAGE.'/test';

    /** @var list<Email> */
    public array $sent = [];
    /** What the mail server answers instead of taking the message. */
    public ?string $error = null;

    public function testItSendsOneMessageToWhoPressesIt(): void
    {
        $client = $this->rider();
        $this->press($client);

        self::assertSame(['The mail server accepted the test email to rider@example.test. Check your inbox and the spam folder: accepted does not yet mean delivered.'], $this->flashes($client));
        self::assertCount(1, $this->sent);
        self::assertSame(['rider@example.test'], array_map(static fn ($to): string => $to->getAddress(), $this->sent[0]->getTo()));
        self::assertFalse($this->user('rider')->wantsAnyEmail(), 'the settings are as they were');
    }

    public function testAnotherAddressCannotBeAskedFor(): void
    {
        $client = $this->rider();
        $token = $this->token($client);
        $client->request('POST', self::URL.'?user=other-rider&email=other-rider@example.test', ['_token' => $token, 'user' => 'other-rider', 'email' => 'other-rider@example.test', 'to' => 'other-rider@example.test']);

        self::assertCount(1, $this->sent);
        self::assertSame('rider@example.test', $this->sent[0]->getTo()[0]->getAddress());
    }

    public function testARiderIsToldWhyAndWhomToAsk(): void
    {
        $client = $this->rider();
        $this->press($client, 'Failed to authenticate on SMTP server with username "x": 535 Bad credentials <b>');

        self::assertSame(['The test email was not sent: the mail server refused the username or password this server signs in with. Let the administrator know.'], $this->flashes($client));
    }

    public function testAnAdministratorAlsoSeesWhatTheMailServerSaid(): void
    {
        $client = $this->rider('admin');
        $this->press($client, 'Connection could not be established with host "mail.test:587": <b>refused</b>');

        self::assertSame(['The test email was not sent: the mail server cannot be reached. Details: Connection could not be established with host "mail.test:587": <b>refused</b>'], $this->flashes($client));
    }

    public function testItWorksFiveTimesInAQuarterOfAnHourForEachUser(): void
    {
        $client = $this->rider();
        for ($time = 1; $time <= 5; ++$time) {
            $this->press($client);
            self::assertStringStartsWith('The mail server accepted', $this->flashes($client)[0]);
        }
        $this->press($client);
        self::assertMatchesRegularExpression('/^You have sent several test emails already. Try again in (1[0-5]|[1-9]) min\.$/', $this->flashes($client)[0]);
        self::assertCount(5, $this->sent);

        $other = $this->rider('other-rider');
        $this->press($other);
        self::assertCount(6, $this->sent);
    }

    public function testItNeedsTheTokenAndASignIn(): void
    {
        $client = $this->rider();
        $client->request('POST', self::URL, ['_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', self::URL);
        self::assertResponseStatusCodeSame(405);

        $visitor = $this->rider(null);
        $visitor->request('POST', self::URL);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $visitor->getResponse()->headers->get('Location'));
        self::assertSame([], $this->sent);
    }

    public function testWithoutAMailServerItCannotBePressed(): void
    {
        $client = $this->rider('rider', new MailSetup('null://null', 'BikeLog <bikelog@example.test>'));
        $page = $client->request('GET', self::PAGE);
        $button = $page->filter('.notifications-test button');
        self::assertNotNull($button->attr('disabled'));
        self::assertCount(1, $page->filter('#'.$button->attr('aria-describedby')));

        $client->request('POST', self::URL, ['_token' => $page->filter('.notifications-test input[name="_token"]')->attr('value')]);
        self::assertSame([], $this->flashes($client));
        self::assertSame([], $this->sent);
    }

    private function token(KernelBrowser $client): string
    {
        $page = $client->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertNull($page->filter('.notifications-test button')->attr('disabled'));

        return (string) $page->filter('.notifications-test input[name="_token"]')->attr('value');
    }

    private function press(KernelBrowser $client, ?string $error = null): void
    {
        $this->error = $error;
        $client->request('POST', self::URL, ['_token' => $this->token($client)]);
        self::assertResponseRedirects(self::PAGE);
    }

    /**
     * A browser of somebody, on a BikeLog whose emails end up in $this->sent or fail with $this->error.
     */
    private function rider(?string $username = 'rider', ?MailSetup $setup = null): KernelBrowser
    {
        $client = $username === null ? $this->browser(null) : $this->browserInEnglish($username);
        // One and the same application answers every request, so it keeps this mailer.
        $client->disableReboot();
        $mailer = new class($this) implements MailerInterface {
            public function __construct(private readonly TestEmailButtonTest $test)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                if ($this->test->error !== null) {
                    throw new TransportException($this->test->error);
                }
                $this->test->sent[] = $message;
            }
        };
        $container = static::getContainer();
        if ($setup !== null) {
            $container->set(MailSetup::class, $setup);
        }
        $container->set(NotificationMailer::class, new NotificationMailer($mailer, $container->get(MailSetup::class), $container->get(LocaleSwitcher::class), $container->get('translator'), $container->get(LocalizedCatalogue::class), 'en'));

        return $client;
    }
}
