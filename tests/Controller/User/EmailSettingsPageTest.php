<?php

namespace App\Tests\Controller\User;

use App\Entity\User\User;
use App\Notification\MailSetup;
use App\Tests\Support\CatalogueWebTestCase;

/**
 * The page where a user chooses which emails to get.
 */
class EmailSettingsPageTest extends CatalogueWebTestCase
{
    private const URL = '/dashboard/notifications';

    public function testItIsForSignedInUsers(): void
    {
        $client = $this->browser(null);
        $client->request('GET', self::URL);

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testEverythingIsOffUntilTheUserSwitchesItOn(): void
    {
        $client = $this->browser('rider');
        $crawler = $client->request('GET', self::URL.'?_locale=en');

        self::assertResponseIsSuccessful();
        self::assertSame('Email notifications', trim($crawler->filter('h1')->text()));
        self::assertCount(3, $crawler->filter('form.notifications-form input[type=checkbox]'));
        self::assertCount(0, $crawler->filter('form.notifications-form input[type=checkbox][checked]'));
        self::assertStringContainsString('rider@example.test', $crawler->filter('.notifications-page__address')->text());
        // Each choice says what it means.
        self::assertStringContainsString('One email when something becomes due soon', $crawler->filter('form.notifications-form')->text());
        // Until a language is chosen, the one being read is offered.
        self::assertSame('en', $crawler->filter('select[name="email_settings[locale]"] option[selected]')->attr('value'));
        self::assertCount(0, $crawler->filter('.notifications-page__not-configured'), 'In tests email counts as set up.');
    }

    public function testTheUserMenuLeadsThere(): void
    {
        $client = $this->browser('rider');
        $crawler = $client->request('GET', '/dashboard?_locale=en');

        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawler->filter('a.dropdown-item[href="'.self::URL.'"]')->count());
    }

    public function testSavingKeepsTheChoicesForThatUserOnly(): void
    {
        $client = $this->browser('rider');
        $client->request('GET', self::URL.'?_locale=en');
        $client->submitForm('Save', [
            'email_settings[emailReminders]' => '1',
            'email_settings[emailYearlyOverview]' => '1',
            'email_settings[locale]' => 'sl',
        ]);

        self::assertSame(['Your email settings are saved.'], $this->flashes($client));
        $rider = $this->user('rider');
        self::assertTrue($rider->wantsEmailReminders());
        self::assertFalse($rider->wantsMonthlyOverview());
        self::assertTrue($rider->wantsYearlyOverview());
        self::assertSame('sl', $rider->getLocale());
        self::assertFalse($this->user('other-rider')->wantsAnyEmail());

        // The page shows what was saved, and switching things off is saved too.
        $crawler = $client->request('GET', self::URL);
        self::assertCount(2, $crawler->filter('form.notifications-form input[type=checkbox][checked]'));
        self::assertSame('sl', $crawler->filter('select[name="email_settings[locale]"] option[selected]')->attr('value'));

        $form = $crawler->filter('form.notifications-form')->form();
        $form['email_settings[emailReminders]']->untick();
        $form['email_settings[emailMonthlyOverview]']->tick();
        $client->submit($form);

        self::assertResponseRedirects(self::URL);
        $this->entityManager()->clear();
        $rider = $this->user('rider');
        self::assertFalse($rider->wantsEmailReminders());
        self::assertTrue($rider->wantsMonthlyOverview());
        self::assertTrue($rider->wantsYearlyOverview());
    }

    public function testALanguageTheApplicationDoesNotHaveIsRefused(): void
    {
        $client = $this->browser('rider');
        $crawler = $client->request('GET', self::URL);
        $form = $crawler->filter('form.notifications-form')->form();
        $values = $form->getPhpValues();
        $values['email_settings']['emailReminders'] = '1';
        $values['email_settings']['locale'] = 'de';

        $client->request('POST', self::URL, $values);

        self::assertFalse($client->getResponse()->isRedirect(), 'The form is shown again.');
        self::assertFalse($this->user('rider')->wantsAnyEmail());
        self::assertNull($this->user('rider')->getLocale());
    }

    public function testThePostNeedsTheTokenOfTheForm(): void
    {
        $client = $this->browser('rider');
        $client->request('GET', self::URL);

        $client->request('POST', self::URL, ['email_settings' => ['emailReminders' => '1', 'locale' => 'en']]);

        self::assertFalse($client->getResponse()->isRedirect());
        self::assertFalse($this->user('rider')->wantsAnyEmail());
    }

    public function testAServerThatCannotSendEmailSaysSoAndTellsOnlyAnAdministratorHowToFixIt(): void
    {
        $client = $this->browser('rider');
        static::getContainer()->set(MailSetup::class, new MailSetup('null://null', 'BikeLog <bikelog@example.test>'));
        $crawler = $client->request('GET', self::URL.'?_locale=en');

        self::assertResponseIsSuccessful();
        $notice = $crawler->filter('.notifications-page__not-configured');
        self::assertCount(1, $notice);
        self::assertStringContainsString('not set up to send email yet', $notice->text());
        self::assertStringNotContainsString('MAILER_DSN', $notice->text());

        $client = $this->browser('admin');
        static::getContainer()->set(MailSetup::class, new MailSetup('null://null', 'BikeLog <bikelog@example.test>'));
        $crawler = $client->request('GET', self::URL.'?_locale=en');

        self::assertStringContainsString('MAILER_DSN', $crawler->filter('.notifications-page__not-configured')->text());
    }

    public function testAnAccountAnAdministratorAddsStartsWithEveryEmailOff(): void
    {
        $admin = $this->browser('admin');
        $crawler = $admin->request('GET', '/admin/user/new?_locale=en');
        self::assertResponseIsSuccessful();

        // The form that adds a user offers no email switches: only the user turns them on.
        $form = null;
        foreach ($crawler->filter('form') as $index => $node) {
            $candidate = $crawler->filter('form')->eq($index)->form();
            if ([] !== array_filter(array_keys($candidate->getValues()), static fn (string $name): bool => str_ends_with($name, '[username]'))) {
                $form = $candidate;
            }
        }
        self::assertNotNull($form);
        self::assertSame([], array_values(array_filter(array_keys($form->getValues()), static fn (string $name): bool => 1 === preg_match('/email[A-Z]|reminder|overview/i', $name))));
        foreach (['[username]' => 'newcomer', '[email]' => 'newcomer@example.test', '[firstName]' => 'New', '[lastName]' => 'Comer', '[password][first]' => 'placeholder-created-1A!', '[password][second]' => 'placeholder-created-1A!'] as $suffix => $value) {
            $name = current(array_filter(array_keys($form->getValues()), static fn (string $name): bool => str_ends_with($name, $suffix)));
            self::assertNotFalse($name, $suffix);
            $form[$name] = $value;
        }
        $admin->submit($form);
        self::assertResponseRedirects();

        $newcomer = $this->user('newcomer');
        self::assertFalse($newcomer->wantsEmailReminders());
        self::assertFalse($newcomer->wantsMonthlyOverview());
        self::assertFalse($newcomer->wantsYearlyOverview());
        self::assertFalse($newcomer->wantsAnyEmail());

        $crawler = $this->browser('newcomer')->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('form.notifications-form input[type=checkbox]'));
        self::assertCount(0, $crawler->filter('form.notifications-form input[type=checkbox][checked]'));
    }

    public function testTheRemindersPageOffersEmailUntilItIsSwitchedOn(): void
    {
        $client = $this->browser('rider');
        $crawler = $client->request('GET', '/dashboard/reminder?_locale=en');
        self::assertCount(1, $crawler->filter('.reminder-page__email-hint a[href="'.self::URL.'"]'));

        $rider = $this->user('rider');
        $rider->changeEmailSettings(true, false, false, 'en', $rider);
        $this->entityManager()->flush();

        $crawler = $this->browser('rider')->request('GET', '/dashboard/reminder?_locale=en');
        self::assertCount(0, $crawler->filter('.reminder-page__email-hint'));
    }

    public function testTheSettingsOfAUserAcceptOnlyTheLanguagesOfTheApplication(): void
    {
        $rider = $this->user('rider');

        $this->expectException(\InvalidArgumentException::class);
        $rider->changeEmailSettings(true, true, true, 'de', $rider);
    }

    public function testChangingTheSettingsLeavesTheRestOfTheAccountAlone(): void
    {
        $rider = $this->user('rider');
        $before = [$rider->getUsername(), $rider->getEmail(), $rider->getPassword(), $rider->getRoles(), $rider->getIsActive()];

        $rider->changeEmailSettings(true, true, false, 'sl', $rider);
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        $rider = $this->user('rider');
        self::assertInstanceOf(User::class, $rider);
        self::assertSame($before, [$rider->getUsername(), $rider->getEmail(), $rider->getPassword(), $rider->getRoles(), $rider->getIsActive()]);
    }
}
