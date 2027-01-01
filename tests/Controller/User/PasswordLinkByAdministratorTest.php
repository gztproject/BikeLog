<?php

namespace App\Tests\Controller\User;

use App\Entity\User\User;
use App\Notification\MailSetup;
use App\Password\PasswordMailer;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * An administrator helps somebody who cannot sign in: with a link by email,
 * or one to pass on. The password itself they neither choose nor see.
 */
final class PasswordLinkByAdministratorTest extends CatalogueWebTestCase
{
    private const PASSWORD = 'placeholder-post-3C!';

    public function testTheAdministratorHasALinkSent(): void
    {
        $old = $this->user('rider')->getPassword();
        $admin = $this->browserInEnglish('admin');
        $admin->submit($this->section($admin, 'rider')->selectButton('Send the link')->form());
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame(['The link for a new password was sent to rider@example.test. It is valid for a day.'], $this->flashes($admin));
        self::assertStringNotContainsString('/password/', str_replace('/password"', '', $admin->getResponse()->getContent()), 'the link is for the user alone');

        self::assertSame('rider@example.test', $email->getTo()[0]->getAddress());
        self::assertStringContainsString('The administrator Admin Tester sends you a link', $email->getTextBody());
        self::assertStringContainsString('valid for a day', $email->getTextBody());
        self::assertSame($old, $this->user('rider')->getPassword(), 'the old password works until there is a new one');

        self::assertSame(1, preg_match('~https?://[^/\s]+(/password/\S+)~', $email->getTextBody(), $found));
        $this->choose($found[1]);
        self::assertTrue($this->hasPassword('rider', self::PASSWORD));
    }

    public function testTheAdministratorPassesALinkOn(): void
    {
        $admin = $this->browserInEnglish('admin');
        $page = $admin->submit($this->section($admin, 'rider')->selectButton('Make a link')->form());
        self::assertResponseIsSuccessful();
        self::assertEmailCount(0);
        self::assertTrue($admin->getResponse()->headers->hasCacheControlDirective('no-store'));
        $link = $page->filter('#password-link')->attr('value');
        self::assertMatchesRegularExpression('~^http://localhost/password/[0-9a-f-]{36}/\d+/[0-9a-f]{64}\?language=en$~', $link);

        self::assertCount(0, $admin->request('GET', $this->page('rider'))->filter('#password-link'), 'it is shown once');
        $this->choose(parse_url($link, PHP_URL_PATH));
        self::assertTrue($this->hasPassword('rider', self::PASSWORD));
    }

    public function testWithoutEmailThereIsOnlyTheLinkToPassOn(): void
    {
        $admin = $this->browserInEnglish('admin');
        $this->restart($admin);
        static::getContainer()->set(MailSetup::class, new MailSetup('null://null', 'BikeLog <bikelog@example.test>'));
        $section = $this->section($admin, 'rider');
        self::assertSame(['Make a link'], $section->filter('button')->each(static fn (Crawler $button): string => $button->text()));

        // From a page that was open since before.
        $page = $admin->request('POST', $section->filter('form')->attr('action'), ['_token' => $section->filter('input[name="_token"]')->attr('value'), 'send' => '1']);
        self::assertCount(1, $page->filter('#password-link'));
        self::assertEmailCount(0);
    }

    public function testAnEmailThatDoesNotLeaveIsNotCalledSent(): void
    {
        $admin = $this->browserInEnglish('admin');
        $form = $this->section($admin, 'rider')->selectButton('Send the link')->form();
        $mailer = new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw new TransportException('550 <b>no</b>');
            }
        };
        $this->restart($admin);
        $container = static::getContainer();
        $container->set(PasswordMailer::class, new PasswordMailer($mailer, $container->get(MailSetup::class), $container->get(LocaleSwitcher::class), $container->get('translator')));
        $admin->submit($form);

        $said = $this->flashes($admin);
        self::assertCount(1, $said);
        self::assertStringStartsWith('The link was not sent. What went wrong: ', $said[0]);
        self::assertStringEndsWith('You can make a link and send it yourself.', $said[0]);
    }

    public function testOnlyAnAdministratorMakesLinksAndNotForThemselves(): void
    {
        $url = '/admin/user/'.$this->user('other-rider')->getId().'/password';
        $rider = $this->browserInEnglish('rider');
        $rider->request('POST', $url);
        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString('/password"', $rider->request('GET', '/user/'.$this->user('rider')->getId())->filter('main')->html());

        $visitor = $this->browser(null);
        $visitor->request('POST', $url);
        self::assertStringEndsWith('/login', $visitor->getResponse()->headers->get('Location'));

        $admin = $this->browserInEnglish('admin');
        $token = $this->section($admin, 'other-rider')->filter('input[name="_token"]')->attr('value');
        $admin->request('POST', $url);
        self::assertResponseStatusCodeSame(403, 'it needs the token of the page');

        self::assertCount(0, $admin->request('GET', $this->page('admin'))->filter('form[action$="/password"]'));
        $admin->request('POST', '/admin/user/'.$this->user('admin')->getId().'/password', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);

        (new \ReflectionProperty(User::class, 'isActive'))->setValue($this->user('other-rider'), false);
        $this->entityManager()->flush();
        self::assertCount(0, $admin->request('GET', $this->page('other-rider'))->filter('form[action$="/password"]'));
        $admin->request('POST', $url, ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        self::assertEmailCount(0);
    }

    /**
     * The next requests share one application, so that it keeps what the test puts into it.
     */
    private function restart(KernelBrowser $client): void
    {
        $client->getKernel()->shutdown();
        $client->getKernel()->boot();
        $client->disableReboot();
    }

    private function page(string $username): string
    {
        return '/admin/user/'.$this->user($username)->getId();
    }

    private function section(KernelBrowser $client, string $username): Crawler
    {
        $form = $client->request('GET', $this->page($username))->filter('main form[action$="/password"]');
        self::assertCount(1, $form, $client->getResponse()->getStatusCode().' '.$username);

        return $form->closest('section');
    }

    private function choose(string $path): void
    {
        $client = $this->browser(null);
        $client->request('GET', '/login?_locale=en');
        $client->submit($client->request('GET', $path)->filter('main form')->form(['form[password][first]' => self::PASSWORD, 'form[password][second]' => self::PASSWORD]));
        self::assertResponseRedirects('/dashboard');
    }

    private function hasPassword(string $username, string $password): bool
    {
        $this->entityManager()->clear();

        return static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($this->user($username), $password);
    }
}
