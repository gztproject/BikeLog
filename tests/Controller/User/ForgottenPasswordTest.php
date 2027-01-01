<?php

namespace App\Tests\Controller\User;

use App\Entity\User\User;
use App\Notification\MailSetup;
use App\Notification\ServerLinks;
use App\Password\PasswordLink;
use App\Password\PasswordLinks;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Who forgot their password asks for a link by email, and chooses a new one
 * there. Nobody finds out on the way who has an account.
 */
final class ForgottenPasswordTest extends CatalogueWebTestCase
{
    private const FORM = '/password/forgotten';
    private const PASSWORD = 'placeholder-post-2B!';

    public function testALinkByEmailLeadsToANewPassword(): void
    {
        $client = $this->browser(null);
        $client->click($client->request('GET', '/login?_locale=en')->selectLink('Forgot your password?')->link());
        self::assertResponseIsSuccessful();
        $email = $this->ask($client, 'rider');

        self::assertSame(['rider@example.test'], array_map(static fn ($to): string => $to->getAddress(), $email->getTo()));
        self::assertSame('A new password for BikeLog', $email->getSubject());
        foreach ([$email->getTextBody(), $email->getHtmlBody()] as $body) {
            self::assertStringContainsString('Choose a password for rider', $body);
            self::assertStringContainsString('valid for an hour', $body);
            self::assertStringNotContainsString('/dashboard', $body, 'somebody who cannot sign in gets nowhere there');
        }
        $asked = $client->followRedirect();
        self::assertStringContainsString('If there is such an account', $asked->filter('main')->text());

        $path = $this->paths($email)[0];
        $phone = $this->browser(null);
        $phone->request('GET', $path);
        $page = $phone->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('en', $page->filter('html')->attr('lang'), 'in the language of the email');
        $page = $phone->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSame('rider', $page->filter('input[autocomplete="username"]')->attr('value'));
        self::assertSame('same-origin', $phone->getResponse()->headers->get('Referrer-Policy'));
        self::assertTrue($phone->getResponse()->headers->hasCacheControlDirective('no-store'));

        $this->choose($phone, $page);
        self::assertSame(['Your password is changed and you are signed in.'], $this->flashes($phone));
        self::assertStringEndsWith('/dashboard', $phone->getRequest()->getUri());
        self::assertTrue($this->hasPassword('rider', self::PASSWORD));
        self::assertFalse($this->hasPassword('other-rider', self::PASSWORD));

        $this->assertGone($path, 'it works once');
    }

    public function testTheNewPasswordSignsEverybodyElseOut(): void
    {
        $path = $this->link('rider');
        $lost = $this->browser('rider');
        $lost->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
        $session = $lost->getCookieJar()->all();

        $client = $this->browser(null);
        $this->choose($client, $client->request('GET', $path));
        self::assertResponseRedirects();

        $lost = $this->browser(null);
        foreach ($session as $cookie) {
            $lost->getCookieJar()->set($cookie);
        }
        $lost->request('GET', '/dashboard');
        self::assertTrue($lost->getResponse()->isRedirect());
        self::assertStringEndsWith('/login', $lost->getResponse()->headers->get('Location'));
    }

    public function testAnAddressWorksAsWellAsAUsername(): void
    {
        $email = $this->ask($this->inEnglish(), ' Rider@Example.TEST ');
        self::assertSame('rider@example.test', $email->getTo()[0]->getAddress());
        self::assertCount(1, $this->paths($email));
    }

    public function testAnAddressWithSeveralAccountsGetsOneEmailWithALinkForEach(): void
    {
        $this->change('other-rider', ['email' => 'rider@example.test']);
        $this->change('admin', ['email' => 'rider@example.test', 'isActive' => false]);
        $email = $this->ask($this->inEnglish(), 'rider@example.test');
        $text = $email->getTextBody();
        self::assertStringContainsString('Choose a password for other-rider: ', $text);
        self::assertStringContainsString('Choose a password for rider: ', $text);
        self::assertStringNotContainsString('for admin', $text);

        $client = $this->inEnglish();
        $shown = [];
        foreach ($this->paths($email) as $path) {
            $shown[] = $client->request('GET', $path)->filter('input[autocomplete="username"]')->attr('value');
        }
        self::assertSame(['other-rider', 'rider'], $shown);

        $this->choose($client, $client->request('GET', $this->paths($email)[0]));
        self::assertTrue($this->hasPassword('other-rider', self::PASSWORD));
        self::assertFalse($this->hasPassword('rider', self::PASSWORD));
    }

    public function testTheAnswerDoesNotTellWhoHasAnAccount(): void
    {
        $this->change('other-rider', ['isActive' => false]);
        $answers = [];
        foreach (['rider' => 1, 'nobody' => 0, 'nobody@example.test' => 0, 'other-rider' => 0, 'other-rider@example.test' => 0] as $who => $emails) {
            $client = $this->browser(null);
            $this->submit($client, $who);
            self::assertEmailCount($emails, null, $who);
            self::assertResponseRedirects('/password/sent');
            $answers[] = $client->followRedirect()->filter('main')->html();
        }
        self::assertCount(1, array_unique($answers));
    }

    public function testNobodyIsSentMoreThanThreeInAnHourAndTheAnswerStaysTheSame(): void
    {
        foreach ([1, 1, 1, 0] as $emails) {
            $client = $this->browser(null);
            $this->submit($client, 'rider');
            self::assertResponseRedirects('/password/sent');
            self::assertEmailCount($emails);
        }
        $this->submit($this->browser(null), 'other-rider');
        self::assertEmailCount(1, null, 'somebody else still gets theirs');
    }

    public function testOneAddressCannotAskForEver(): void
    {
        $client = $this->inEnglish();
        for ($i = 0; $i < 10; ++$i) {
            $this->submit($client, 'nobody'.$i);
            self::assertResponseRedirects();
        }
        $page = $this->submit($client, 'rider');
        self::assertFalse($client->getResponse()->isRedirect());
        self::assertStringContainsString('Too many attempts. Try again in an hour.', $page->filter('main')->text());
        self::assertEmailCount(0);
    }

    public function testItAsksForSomethingToLookFor(): void
    {
        $client = $this->inEnglish();
        $page = $this->submit($client, '  ');
        self::assertStringContainsString('Enter your username or email address.', $page->filter('form')->text());
        self::assertEmailCount(0);
    }

    /**
     * @dataProvider brokenLinks
     */
    public function testALinkStopsWorking(callable $break): void
    {
        $path = $this->link('rider');
        $broken = $break($this, $path) ?? $path;
        $this->assertGone($broken);

        $client = $this->browser(null);
        $client->request('POST', $broken, ['form' => ['password' => ['first' => self::PASSWORD, 'second' => self::PASSWORD]]]);
        self::assertResponseStatusCodeSame(410);
        self::assertFalse($this->hasPassword('rider', self::PASSWORD));
    }

    public function brokenLinks(): iterable
    {
        yield 'an hour later' => [static fn (self $test): string => $test->link('rider', '-1 second')];
        yield 'with a later end' => [static fn (self $test, string $path): string => preg_replace_callback('~/(\d+)/~', static fn (array $until): string => '/'.($until[1] + 86400).'/', $path)];
        yield 'for somebody else' => [static fn (self $test, string $path): string => str_replace((string) $test->user('rider')->getId(), (string) $test->user('admin')->getId(), $path)];
        yield 'made up' => [static fn (self $test, string $path): string => substr($path, 0, -64).str_repeat('0', 64)];
        yield 'after the account was deleted' => [static function (self $test): void { $test->change('rider', ['isActive' => false]); }];
        yield 'after the password was changed' => [static function (self $test): void { $test->change('rider', ['password' => 'another hash']); }];
        yield 'after the address was changed' => [static function (self $test): void { $test->change('rider', ['email' => 'new@example.test']); }];
    }

    /**
     * @dataProvider mistakes
     */
    public function testAMistakeUsesNothingUp(string $first, string $second, string $said): void
    {
        $client = $this->browser(null);
        $page = $this->choose($client, $client->request('GET', $this->link('rider').'?_locale=en'), $first, $second);
        self::assertFalse($client->getResponse()->isRedirect());
        self::assertStringContainsString($said, $page->filter('form')->text());
        self::assertSame(1, substr_count($page->filter('form')->text(), $said));

        $this->choose($client, $page);
        self::assertResponseRedirects('/dashboard');
    }

    public function mistakes(): iterable
    {
        yield 'short' => ['short', 'short', 'at least 8 characters'];
        yield 'two different ones' => [self::PASSWORD, 'something else', 'The two passwords are not the same.'];
        yield 'none' => ['', '', 'Choose a password.'];
    }

    public function testTheLinkStartsWithTheAddressOfTheServerAndNotWithThatOfTheRequest(): void
    {
        $client = $this->browser(null);
        $client->disableReboot();
        $container = static::getContainer();
        $container->set(ServerLinks::class, new ServerLinks($container->get('router'), 'https://bikelog.example.test/app'));
        $client->setServerParameter('HTTP_HOST', 'elsewhere.example.test');
        $email = $this->ask($client, 'rider');
        self::assertStringContainsString(': https://bikelog.example.test/app/password/', $email->getTextBody());
        self::assertStringNotContainsString('elsewhere', $email->getTextBody().$email->getHtmlBody());

        $client->request('GET', '/login');
        self::assertEmailCount(0, null, 'the same application does not send it again with the next page');
    }

    public function testWithoutAnAddressOfTheServerNobodyCanHaveLinksSent(): void
    {
        $client = $this->browser(null);
        $client->setServerParameter('HTTP_HOST', 'elsewhere.example.test');
        $page = $client->request('GET', self::FORM.'?_locale=en');
        self::assertStringContainsString('Ask an administrator', $page->filter('main')->text());
        self::assertCount(0, $page->filter('main form'));

        $client->request('POST', self::FORM, ['form' => ['who' => 'rider']]);
        self::assertEmailCount(0);
    }

    public function testAServerThatCannotSendEmailSaysWhoToAsk(): void
    {
        $client = $this->browser(null);
        static::getContainer()->set(MailSetup::class, new MailSetup('null://null', 'BikeLog <bikelog@example.test>'));
        $page = $client->request('GET', self::FORM.'?_locale=en');
        self::assertStringContainsString('Ask an administrator', $page->filter('main')->text());
        self::assertCount(0, $page->filter('main form'));
    }

    public function testTheEmailIsInTheLanguageOfTheAccountOrElseOfThePage(): void
    {
        $slovenian = $this->browser(null);
        $slovenian->request('GET', self::FORM.'?_locale=sl');
        self::assertSame('Novo geslo za BikeLog', $this->ask($slovenian, 'rider')->getSubject());

        $this->change('other-rider', ['locale' => 'sl']);
        $email = $this->ask($this->browser(null), 'other-rider');
        self::assertSame('Novo geslo za BikeLog', $email->getSubject());
        self::assertStringContainsString('Povezava deluje enkrat', $email->getTextBody());
    }

    private function inEnglish(): KernelBrowser
    {
        $client = $this->browser(null);
        $client->request('GET', '/login?_locale=en');

        return $client;
    }

    /**
     * Fills in the form and expects an email.
     */
    private function ask(KernelBrowser $client, string $who): Email
    {
        $this->submit($client, $who);
        self::assertResponseRedirects('/password/sent');
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    private function submit(KernelBrowser $client, string $who): Crawler
    {
        return $client->submit($client->request('GET', self::FORM)->filter('main form')->form(['form[who]' => $who]));
    }

    private function choose(KernelBrowser $client, Crawler $page, string $first = self::PASSWORD, string $second = self::PASSWORD): Crawler
    {
        return $client->submit($page->filter('main form')->form(['form[password][first]' => $first, 'form[password][second]' => $second]));
    }

    /**
     * @return list<string>
     */
    private function paths(Email $email): array
    {
        self::assertGreaterThan(0, preg_match_all('~https?://[^/\s]+(/password/[0-9a-f-]{36}/\d+/[0-9a-f]{64}\?language=(?:en|sl))\s~', $email->getTextBody(), $found));
        foreach ($found[1] as $path) {
            self::assertStringContainsString($path, $email->getHtmlBody());
        }

        return $found[1];
    }

    private function link(string $username, string $validFor = PasswordLink::AN_HOUR): string
    {
        $container = static::getContainer();

        return parse_url($container->get(PasswordLinks::class)->make($this->user($username), $validFor, 'sl')->url, PHP_URL_PATH);
    }

    private function assertGone(string $path, string $why = ''): void
    {
        $client = $this->browser(null);
        $page = $client->request('GET', strtok($path, '?').'?_locale=en');
        self::assertSame(410, $client->getResponse()->getStatusCode(), $why);
        self::assertStringContainsString('This link no longer works', $page->filter('main')->text());
        self::assertCount(0, $page->filter('input[type="password"]'));
    }

    private function hasPassword(string $username, string $password): bool
    {
        $this->entityManager()->clear();

        return static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($this->user($username), $password);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function change(string $username, array $values): void
    {
        $user = $this->user($username);
        foreach ($values as $property => $value) {
            (new \ReflectionProperty(User::class, $property))->setValue($user, $value);
        }
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }
}
