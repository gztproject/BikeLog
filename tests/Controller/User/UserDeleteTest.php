<?php

namespace App\Tests\Controller\User;

use App\Entity\Bike\Bike;
use App\Entity\User\User;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Deleting a user switches the account off and keeps what they recorded:
 * their vehicles, their history and everything they created refer to the
 * account, so removing the row fails on a real database.
 */
class UserDeleteTest extends CatalogueWebTestCase
{
    public function testDeletingAUserSwitchesTheAccountOffAndKeepsWhatTheyRecorded(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $rider = $this->user('rider');
        $rider->changeEmailSettings(true, true, true, 'en', $rider);
        $this->entityManager()->flush();

        $admin = $this->browser('admin');
        $admin->request('POST', '/admin/user/'.$rider->getId().'/delete', ['token' => $this->deleteToken($admin, $rider)]);

        self::assertResponseRedirects('/admin/user');
        self::assertSame(['User deleted. They can no longer sign in; what they recorded is kept.'], $this->flashes($admin));

        $this->entityManager()->clear();
        $rider = $this->user('rider');
        self::assertFalse($rider->isEnabled());
        self::assertFalse($rider->wantsAnyEmail(), 'A deleted user gets no email.');
        $kept = $this->entityManager()->find(Bike::class, $bike->getId());
        self::assertInstanceOf(Bike::class, $kept);
        self::assertTrue($kept->getOwner()->getId()->equals($rider->getId()));

        // The list shows them apart, with a way back.
        $crawler = $admin->request('GET', '/admin/user?_locale=en');
        $active = $crawler->filter('.user-table')->first()->text();
        self::assertStringNotContainsString(' rider@example.test', $active);
        self::assertStringContainsString('admin@example.test', $active);
        self::assertStringContainsString('other-rider@example.test', $active);
        $deleted = $crawler->filter('.user-admin-page__deleted');
        self::assertStringContainsString(' rider@example.test', $deleted->text());
        self::assertStringNotContainsString('other-rider', $deleted->text());
        self::assertCount(1, $deleted->filter('form[action="/admin/user/'.$rider->getId().'/restore"]'));
        self::assertStringNotContainsString('migrator', $deleted->text(), 'The account the migrations write as is not a deleted user.');
    }

    public function testADeletedUserCannotSignIn(): void
    {
        // Signing in works for the account as it is.
        $client = $this->browser(null);
        $this->signIn($client, 'rider');
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        $this->delete('rider');

        $client = $this->browser(null);
        $this->signIn($client, 'rider');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
        $crawler = $client->followRedirect();
        // The same answer as for a wrong password: the page does not say that the account exists.
        self::assertStringContainsString('Invalid credentials.', $crawler->filter('body')->text());
        $client->request('GET', '/dashboard');
        self::assertResponseRedirects();
    }

    public function testADeletedUserIsSignedOutOfAnOpenSession(): void
    {
        $client = $this->browser('rider');
        $client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();

        $this->delete('rider');

        $client->request('GET', '/dashboard');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
        $client->request('GET', '/dashboard/reminder');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        // Someone else's session is not touched.
        $other = $this->browser('other-rider');
        $other->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
    }

    public function testRestoringGivesTheAccountBack(): void
    {
        $this->delete('rider');
        $rider = $this->user('rider');

        $admin = $this->browser('admin');
        $crawler = $admin->request('GET', '/admin/user?_locale=en');
        $token = $crawler->filter('.user-admin-page__deleted input[name="token"]')->attr('value');
        $admin->request('POST', '/admin/user/'.$rider->getId().'/restore', ['token' => $token]);

        self::assertResponseRedirects('/admin/user');
        self::assertSame(['User restored. They can sign in again.'], $this->flashes($admin));
        $this->entityManager()->clear();
        self::assertTrue($this->user('rider')->isEnabled());

        $client = $this->browser(null);
        $this->signIn($client, 'rider');
        self::assertStringNotContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        $crawler = $admin->request('GET', '/admin/user');
        self::assertCount(0, $crawler->filter('.user-admin-page__deleted'));
    }

    public function testAnAdministratorCannotDeleteTheirOwnAccount(): void
    {
        $admin = $this->browser('admin');
        $self = $this->user('admin');
        // The token comes from another user's page: the administrator's own page offers no delete.
        $token = $this->deleteToken($admin, $this->user('rider'));
        $crawler = $admin->request('GET', '/admin/user/'.$self->getId());
        self::assertCount(0, $crawler->filter('#delete-form'));

        $admin->request('POST', '/admin/user/'.$self->getId().'/delete', ['token' => $token]);

        self::assertSame(['You cannot delete your own account.'], $this->flashes($admin));
        $this->entityManager()->clear();
        self::assertTrue($this->user('admin')->isEnabled());
    }

    public function testOnlyAnAdministratorIsOfferedDeleteAndMayUseIt(): void
    {
        $rider = $this->browser('rider');
        $own = $this->user('rider');
        $other = $this->user('other-rider');

        // A rider's own profile: no delete, on the page or behind it.
        $crawler = $rider->request('GET', '/user/'.$own->getId().'?_locale=en');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#delete-form'));
        self::assertStringNotContainsString('Delete user', $crawler->filter('body')->text());
        $crawler = $rider->request('GET', '/user/'.$own->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#delete-form'));

        foreach ([$own, $other] as $target) {
            $rider->request('POST', '/admin/user/'.$target->getId().'/delete', ['token' => 'anything']);
            self::assertResponseStatusCodeSame(403);
            $rider->request('POST', '/admin/user/'.$target->getId().'/restore', ['token' => 'anything']);
            self::assertResponseStatusCodeSame(403);
        }
        $this->entityManager()->clear();
        self::assertTrue($this->user('rider')->isEnabled());
        self::assertTrue($this->user('other-rider')->isEnabled());

        // An administrator is offered it on another user's page, with what it does spelled out.
        $admin = $this->browser('admin');
        $crawler = $admin->request('GET', '/admin/user/'.$own->getId().'?_locale=en');
        $form = $crawler->filter('#delete-form');
        self::assertCount(1, $form);
        self::assertStringContainsString('no longer be able to sign in', (string) $form->attr('data-confirm'));
        self::assertStringContainsString('rider', (string) $form->attr('data-confirm'));
    }

    public function testNothingIsDeletedOrRestoredWithoutTheTokenOfThePage(): void
    {
        $admin = $this->browser('admin');
        $rider = $this->user('rider');

        $admin->request('POST', '/admin/user/'.$rider->getId().'/delete', ['token' => 'made-up']);
        self::assertResponseRedirects('/admin/user');
        $this->entityManager()->clear();
        self::assertTrue($this->user('rider')->isEnabled());

        $this->delete('rider');
        $admin->request('POST', '/admin/user/'.$rider->getId().'/restore', ['token' => 'made-up']);
        self::assertResponseRedirects('/admin/user');
        $this->entityManager()->clear();
        self::assertFalse($this->user('rider')->isEnabled());
    }

    private function delete(string $username): void
    {
        $this->user($username)->deactivate($this->user('admin'));
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }

    private function deleteToken(KernelBrowser $client, User $user): string
    {
        $crawler = $client->request('GET', '/admin/user/'.$user->getId().'?_locale=en');
        self::assertResponseIsSuccessful();

        return (string) $crawler->filter('#delete-form input[name="token"]')->attr('value');
    }

    /**
     * Fills in the sign-in page the way a person does. Every test account has
     * the password of the test fixtures.
     */
    private function signIn(KernelBrowser $client, string $username): void
    {
        $crawler = $client->request('GET', '/login?_locale=en');
        $client->request('POST', '/login', [
            '_username' => $username,
            '_password' => 'placeholder',
            '_csrf_token' => $crawler->filter('input[name="_csrf_token"]')->attr('value'),
        ]);
    }
}
