<?php

namespace App\Tests\Security;

use App\Entity\User\UpdateUserCommand;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * A phone stays signed in: for a year after it was last used, in the language
 * that was chosen on it, and until the password is changed.
 */
final class StaySignedInTest extends CatalogueWebTestCase
{
    private const YEAR = 365 * 24 * 3600;

    public function testADeviceStaysSignedInForAYearFromItsLastUse(): void
    {
        $client = $this->signIn(true);
        $cookie = $client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($cookie);
        self::assertEqualsWithDelta(time() + self::YEAR, (int) $cookie->getExpiresTime(), 60);
        self::assertTrue($cookie->isHttpOnly());

        $this->endSession($client);
        $client->request('GET', '/dashboard/refueling');
        self::assertResponseIsSuccessful();

        // The year starts again.
        $renewed = $this->cookieSent($client, 'REMEMBERME');
        self::assertNotNull($renewed);
        self::assertEqualsWithDelta(time() + self::YEAR, $renewed->getExpiresTime(), 60);
    }

    public function testWithoutTheTickTheSessionIsTheEndOfIt(): void
    {
        $client = $this->signIn(false);
        self::assertNull($client->getCookieJar()->get('REMEMBERME'));

        $this->endSession($client);
        $client->request('GET', '/dashboard');
        self::assertResponseRedirects('/login');
    }

    public function testANewPasswordSignsOutEveryDevice(): void
    {
        $inUse = $this->signIn(true);
        $jar = clone $inUse->getCookieJar();

        $user = $this->user('rider');
        $command = new UpdateUserCommand();
        $user->mapTo($command);
        $command->oldPassword = 'placeholder';
        $command->password = 'another-placeholder';
        $user->update($command, $user, static::getContainer()->get(UserPasswordHasherInterface::class));
        $this->entityManager()->flush();

        $inUse->request('GET', '/dashboard');
        self::assertResponseRedirects('/login', null, 'A device with an open session.');

        $client = $this->browser(null);
        $client->getCookieJar()->set($jar->get('REMEMBERME'));
        $client->request('GET', '/dashboard');
        self::assertResponseRedirects('/login', null, 'A device that was not used for a while.');
    }

    public function testADeletedAccountDoesNotStaySignedIn(): void
    {
        $client = $this->signIn(true);
        $this->endSession($client);

        $user = $this->user('rider');
        $user->deactivate($this->user('admin'));
        $this->entityManager()->flush();

        $client->request('GET', '/dashboard');
        self::assertResponseRedirects('/login');
    }

    public function testSigningOutForgetsTheDevice(): void
    {
        $client = $this->signIn(true);
        $client->request('GET', '/logout');
        $this->endSession($client);

        $client->request('GET', '/dashboard');
        self::assertResponseRedirects('/login');
    }

    public function testWhoeverIsSignedInIsNotAskedToSignIn(): void
    {
        $client = $this->signIn(true);
        foreach (['/', '/login'] as $url) {
            $client->request('GET', $url);
            self::assertResponseRedirects('/dashboard', null, $url);

            $this->endSession($client);
            $client->request('GET', $url);
            self::assertResponseRedirects('/dashboard', null, $url.' after the session ended');
        }
    }

    public function testAShortcutOpenedSignedOutLeadsOnToItsVehicle(): void
    {
        $url = '/dashboard/refueling/new/'.$this->addBike('rider', null)->getId();
        $client = $this->browser(null);
        $client->request('GET', $url);
        self::assertResponseRedirects('/login');

        $this->submitSignIn($client, true);
        self::assertSame($url, parse_url((string) $client->getResponse()->headers->get('Location'), PHP_URL_PATH));
    }

    public function testAFormLeftOpenUntilTheSessionEndedIsSavedTheSecondTime(): void
    {
        $bike = $this->addBike('rider', null);
        $client = $this->signIn(true);
        $form = $client->request('GET', '/dashboard/refueling/new/'.$bike->getId().'?_locale=en')->filter('form.pump')->form();
        $prefix = $form->getName();
        $form[$prefix.'[odometer]'] = '10200';
        $form[$prefix.'[fuelQuantity]'] = '11.5';
        $form[$prefix.'[price]'] = '18.4';
        $this->endSession($client);

        $page = $client->submit($form);
        self::assertStringContainsString('What you entered is still here.', $page->filter('form.pump')->text());
        self::assertSame('10200', $page->filter('input[name$="[odometer]"]')->attr('value'));

        $client->submit($page->filter('form.pump')->form());
        self::assertResponseRedirects('/dashboard/refueling?bike='.$bike->getId());
    }

    public function testTheChosenLanguageOutlastsTheSession(): void
    {
        $client = $this->signIn(true);
        $client->request('GET', '/dashboard?_locale=en');
        $this->endSession($client);

        $page = $client->request('GET', '/dashboard');
        self::assertSame('en', $page->filter('html')->attr('lang'));
        // Counted anew, like the cookie that keeps the device signed in.
        self::assertEqualsWithDelta(time() + self::YEAR, $this->cookieSent($client, 'bikelog_locale')?->getExpiresTime(), 2 * 24 * 3600);
        self::assertSame('en', $client->request('GET', '/dashboard/bike')->filter('html')->attr('lang'));

        $client->request('GET', '/dashboard?_locale=sl');
        $this->endSession($client);
        self::assertSame('sl', $client->request('GET', '/dashboard')->filter('html')->attr('lang'));
    }

    public function testTheLanguageOfThePhoneOutlastsTheSessionToo(): void
    {
        $client = $this->browser(null);
        $client->request('GET', '/', [], [], ['HTTP_ACCEPT_LANGUAGE' => 'en-GB,en;q=0.9']);
        $this->submitSignIn($client, true);
        $this->endSession($client);

        self::assertSame('en', $client->request('GET', '/dashboard')->filter('html')->attr('lang'));
    }

    public function testALanguageTheAppDoesNotHaveIsIgnored(): void
    {
        $client = $this->browser(null);
        $client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('bikelog_locale', '../../etc'));

        self::assertSame('sl', $client->request('GET', '/login')->filter('html')->attr('lang'));
        self::assertNull($this->cookieSent($client, 'bikelog_locale'));
    }

    private function signIn(bool $stay): KernelBrowser
    {
        $client = $this->browser(null);
        $this->submitSignIn($client, $stay);
        self::assertResponseRedirects('/dashboard');

        return $client;
    }

    private function submitSignIn(KernelBrowser $client, bool $stay): void
    {
        $form = $client->request('GET', '/login')->filter('.sign-in form')->form(['_username' => 'rider', '_password' => 'placeholder']);
        if ($stay) {
            $form['_remember_me']->tick();
        }
        $client->submit($form);
    }

    /** What the server does with a session nobody used for a while. */
    private function endSession(KernelBrowser $client): void
    {
        $client->getCookieJar()->expire('MOCKSESSID');
    }

    private function cookieSent(KernelBrowser $client, string $name): ?Cookie
    {
        foreach ($client->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }
}
