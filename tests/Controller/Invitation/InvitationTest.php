<?php

namespace App\Tests\Controller\Invitation;

use App\Entity\Invitation\Invitation;
use App\Entity\User\User;
use App\Entity\Workshop\CreateWorkshopCommand;
use App\Entity\Workshop\VehicleShare;
use App\Entity\Workshop\Workshop;
use App\Invitation\InvitationMailer;
use App\Notification\MailSetup;
use App\Notification\ServerLinks;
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
 * Invitations by email. The mechanic is "other-rider" with the workshop
 * Fast Fix, "admin" invites to BikeLog, and "rider" has an account already.
 */
final class InvitationTest extends CatalogueWebTestCase
{
    private const USERS = '/admin/user';
    private const PASSWORD = 'placeholder-post-1A!';

    private string $workshop;

    protected function setUp(): void
    {
        $this->enforceForeignKeys();
        parent::setUp();

        $command = new CreateWorkshopCommand();
        $command->name = 'Fast Fix';
        $mechanic = $this->user('other-rider');
        $workshop = $mechanic->createWorkshop($command);
        $workshop->addClient($mechanic, $mechanic);
        $this->workshop = (string) $this->save($workshop)->getId();
    }

    public function testAClientWithoutAnAccountMakesOneAndChoosesWhatToShare(): void
    {
        $email = $this->invite('other-rider', 'Ana.Novak@example.test');
        self::assertSame(['Ana.Novak@example.test'], array_map(static fn ($to): string => $to->getAddress(), $email->getTo()));
        self::assertSame('Fast Fix invites you to BikeLog', $email->getSubject());
        foreach ([$email->getTextBody(), $email->getHtmlBody()] as $body) {
            self::assertStringContainsString('The workshop Fast Fix (Other-rider Tester)', $body);
            self::assertStringContainsString((new \DateTime('+14 days'))->format('j. n. Y'), $body);
            self::assertStringNotContainsString('/dashboard', $body, 'somebody without an account gets nowhere there');
            self::assertStringNotContainsString('other-rider@example.test', $body);
        }

        $client = $this->browser(null);
        $page = $this->open($client, $email);
        self::assertStringContainsString('The workshop Fast Fix (Other-rider Tester) invites you', $page->filter('main')->text());
        self::assertSame('en', $page->filter('html')->attr('lang'), 'in the language of the email');
        $this->open($client, $email);
        self::assertSame(1, $this->waiting(), 'opening it uses nothing up');

        $client->submit($this->account($page));
        self::assertStringStartsWith('Your account is ready. Add your vehicle', $this->flashes($client)[0]);
        self::assertStringEndsWith($this->workshopPage(), $client->getRequest()->getUri());

        $ana = $this->user('ana');
        self::assertSame(['Ana.Novak@example.test', 'Ana Novak', ['ROLE_USER'], 'other-rider'], [$ana->getEmail(), $ana->getFullname(), $ana->getRoles(), $ana->getCreatedBy()->getUsername()]);
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($ana, self::PASSWORD));
        self::assertTrue($this->entityManager()->find(Workshop::class, $this->workshop)->hasClient($ana));
        self::assertSame(0, $this->entityManager()->getRepository(VehicleShare::class)->count([]), 'nothing is shared for them');
        self::assertSame(0, $this->waiting());

        $other = $this->browser(null);
        $this->open($other, $email);
        self::assertResponseStatusCodeSame(410, 'it works once');
    }

    public function testANewUserChoosesTheirOwnUsernameAndPassword(): void
    {
        $email = $this->invite('admin', 'ana@example.test');
        self::assertSame('Admin Tester invites you to BikeLog', $email->getSubject());
        self::assertStringNotContainsString('workshop', $email->getTextBody());

        $client = $this->browser(null);
        $client->submit($this->account($this->open($client, $email)));
        self::assertSame(['Your account is ready. Add your first vehicle to start.'], $this->flashes($client));
        self::assertStringEndsWith('/dashboard', $client->getRequest()->getUri());
        self::assertFalse($this->user('ana')->isAdmin());
    }

    public function testMoreThanTheFormAsksForIsNotTaken(): void
    {
        $email = $this->invite('admin', 'ana@example.test');
        $client = $this->browser(null);
        $form = $this->account($this->open($client, $email));
        $values = $form->getPhpValues();
        $values['new_account'] += ['isRoleAdmin' => '1', 'email' => 'elsewhere@example.test'];
        $client->request('POST', $form->getUri(), $values);

        self::assertFalse($client->getResponse()->isRedirect());
        self::assertNull($this->entityManager()->getRepository(User::class)->findOneBy(['username' => 'ana']));
        self::assertSame(1, $this->waiting());
    }

    /**
     * @dataProvider mistakes
     */
    public function testAMistakeUsesNothingUp(array $typed, string $said): void
    {
        $email = $this->invite('admin', 'ana@example.test');
        $client = $this->browser(null);
        $form = $this->account($this->open($client, $email));
        foreach ($typed as $field => $value) {
            $form['new_account['.$field.']'] = $value;
        }
        $page = $client->submit($form);

        self::assertStringContainsString($said, $page->filter('form[name="new_account"]')->text());
        $client->submit($this->account($page));
        self::assertSame('ana', $this->user('ana')->getUsername());
    }

    public function mistakes(): iterable
    {
        yield 'the username is taken' => [['username' => 'rider'], 'This username is taken.'];
        yield 'the username is taken, and two passwords' => [['username' => 'rider', 'password][second' => 'something else'], 'This username is taken.'];
        yield 'no username' => [['username' => ' '], 'Enter a username.'];
        yield 'a short password' => [['password][first' => 'short', 'password][second' => 'short'], 'at least 8 characters'];
        yield 'two passwords' => [['password][second' => 'something else'], 'The two passwords are not the same.'];
        yield 'no password' => [['password][first' => '', 'password][second' => ''], 'Choose a password.'];
        yield 'no name' => [['lastName' => ''], 'Enter your last name.'];
    }

    public function testAClientWithAnAccountSignsInAndIsBackAtTheInvitation(): void
    {
        $tracer = (string) $this->addBike('rider', null, 'Tracer')->getId();
        $email = $this->invite('other-rider', 'RIDER@example.test');
        $client = $this->browser(null);
        $page = $this->open($client, $email);
        self::assertStringContainsString('There is already an account for RIDER@example.test.', $page->filter('main')->text());
        self::assertCount(0, $page->filter('form[name="new_account"]'));

        $login = $client->click($page->filter('main')->selectLink('Sign in')->link());
        foreach (['wrong', 'placeholder'] as $password) {
            $client->submit($login->filter('main form')->form(['_username' => 'rider', '_password' => $password]));
            $login = $client->followRedirect();
        }
        self::assertStringEndsWith($this->path($email), $client->getRequest()->getUri());
        self::assertSame(0, $this->entityManager()->getRepository(VehicleShare::class)->count([]));

        $form = $login->filter('form.sharing')->form();
        $form['vehicles'][0]->tick();
        $client->submit($form);
        self::assertSame(['Sharing is saved.'], $this->flashes($client));
        $shares = $this->entityManager()->getRepository(VehicleShare::class)->findAll();
        self::assertSame([$tracer], array_map(static fn (VehicleShare $share): string => (string) $share->getBike()->getId(), $shares));
        self::assertSame(0, $this->waiting());
    }

    public function testSharingThroughAnInvitationNeedsTheToken(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $email = $this->invite('other-rider', 'rider@example.test');
        $rider = $this->browserInEnglish('rider');
        $rider->request('POST', $this->path($email), ['vehicles' => [(string) $bike->getId()]]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->waiting());
    }

    public function testTheMechanicIsNotToldWhoHasAnAccount(): void
    {
        $said = [];
        foreach (['rider@example.test', 'nobody@example.test'] as $address) {
            $mechanic = $this->browserInEnglish('other-rider');
            $this->send($mechanic, $address);
            $said[] = str_replace($address, '', $this->flashes($mechanic)[0]);
        }
        self::assertSame($said[0], $said[1]);
    }

    public function testAnAdministratorIsToldWhoHasAnAccount(): void
    {
        $this->entityManager()->getConnection()->executeStatement("UPDATE app_users SET is_active = 0, updated_by_id = created_by_id WHERE username = 'other-rider'");
        $admin = $this->browserInEnglish('admin');
        foreach ([
            'Rider@example.test' => 'There is already an account with this address: rider.',
            'other-rider@example.test' => 'This address belongs to the deleted user other-rider. Restore them in the list below.',
            'not an address' => 'This is not a valid email address.',
            '' => 'This is not a valid email address.',
        ] as $address => $answer) {
            $this->send($admin, $address);
            self::assertSame([$answer], $this->flashes($admin));
        }
        self::assertSame(0, $this->waiting());
    }

    public function testADeletedUserDoesNotComeBackThroughAWorkshop(): void
    {
        $this->entityManager()->getConnection()->executeStatement("UPDATE app_users SET is_active = 0, updated_by_id = created_by_id WHERE username = 'rider'");
        $email = $this->invite('other-rider', 'rider@example.test');
        $client = $this->browser(null);
        $page = $this->open($client, $email);

        self::assertStringContainsString('is switched off', $page->filter('main')->text());
        self::assertCount(0, $page->filter('form[name="new_account"]'));
        $client->request('POST', $this->path($email), ['new_account' => ['username' => 'again']]);
        self::assertNull($this->entityManager()->getRepository(User::class)->findOneBy(['username' => 'again']));
    }

    public function testSendingItAgainReplacesTheLink(): void
    {
        $first = $this->invite('other-rider', 'ana@example.test');
        $mechanic = $this->browserInEnglish('other-rider');
        $list = $mechanic->request('GET', $this->workshopPage())->filter('.invited');
        self::assertStringContainsString('ana@example.test', $list->text());
        $mechanic->submit($list->selectButton('Send again')->form());
        $second = $this->sent();
        self::assertSame(['The invitation to ana@example.test is sent. It is valid for 14 days.'], $this->flashes($mechanic));
        // Typed in once more, in other letters, it is still the same person.
        $this->send($mechanic, 'ANA@example.test');
        $third = $this->sent();

        self::assertSame(1, $this->waiting());
        foreach ([[$first, 410], [$second, 410], [$third, 200]] as [$email, $status]) {
            $client = $this->browser(null);
            $this->open($client, $email);
            self::assertResponseStatusCodeSame($status);
        }
    }

    public function testAWithdrawnInvitationNoLongerWorks(): void
    {
        $email = $this->invite('admin', 'ana@example.test');
        $admin = $this->browserInEnglish('admin');
        $admin->submit($admin->request('GET', self::USERS)->filter('.invited')->selectButton('Withdraw')->form());
        self::assertSame(['The invitation to ana@example.test is withdrawn. Its link no longer works.'], $this->flashes($admin));
        self::assertCount(0, $admin->getCrawler()->filter('.invited'));

        $client = $this->browser(null);
        $this->open($client, $email);
        self::assertResponseStatusCodeSame(410);
        $client->request('GET', '/invitation/'.str_repeat('0', 64));
        self::assertResponseStatusCodeSame(410);
    }

    /**
     * @dataProvider endings
     */
    public function testItStopsWorking(string $who, string $change): void
    {
        $email = $this->invite($who, 'ana@example.test');
        $this->entityManager()->getConnection()->executeStatement($change, str_contains($change, '?') ? [(new \DateTime('-1 minute'))->format('Y-m-d H:i:s')] : []);

        $client = $this->browser(null);
        $this->open($client, $email);
        self::assertResponseStatusCodeSame(410);
        $client->request('POST', $this->path($email), ['new_account' => ['username' => 'ana']]);
        self::assertResponseStatusCodeSame(410);
    }

    public function endings(): iterable
    {
        yield 'when it is too old' => ['other-rider', 'UPDATE invitation SET expires_on = ?'];
        yield 'when the mechanic is deleted' => ['other-rider', "UPDATE app_users SET is_active = 0 WHERE username = 'other-rider'"];
        yield 'when the administrator is deleted' => ['admin', "UPDATE app_users SET is_active = 0 WHERE username = 'admin'"];
    }

    public function testAnExpiredOneCanBeSentAgainForAMonthAndIsThenForgotten(): void
    {
        $this->invite('other-rider', 'ana@example.test');
        $this->invite('other-rider', 'old@example.test');
        $database = $this->entityManager()->getConnection();
        $database->executeStatement("UPDATE invitation SET expires_on = ? WHERE email = 'ana@example.test'", [(new \DateTime('-29 days'))->format('Y-m-d H:i:s')]);
        $database->executeStatement("UPDATE invitation SET expires_on = ? WHERE email = 'old@example.test'", [(new \DateTime('-31 days'))->format('Y-m-d H:i:s')]);

        $mechanic = $this->browserInEnglish('other-rider');
        self::assertStringContainsString('expired', $mechanic->request('GET', $this->workshopPage())->filter('.invited')->text());
        $this->send($mechanic, 'new@example.test');
        $this->flashes($mechanic);
        $addresses = $database->fetchFirstColumn('SELECT email FROM invitation ORDER BY email');
        self::assertSame(['ana@example.test', 'new@example.test'], $addresses);
    }

    public function testDeletingTheWorkshopEndsItsInvitations(): void
    {
        $email = $this->invite('other-rider', 'ana@example.test');
        $mechanic = $this->browserInEnglish('other-rider');
        $mechanic->request('GET', $this->workshopPage().'/edit');
        $mechanic->submitForm('Delete this workshop');
        self::assertSame(['The workshop is deleted.'], $this->flashes($mechanic));
        self::assertSame(0, $this->waiting());
        $this->open($this->browser(null), $email);
        self::assertResponseStatusCodeSame(410);
    }

    public function testOnlyWhoMayInviteDoes(): void
    {
        $this->invite('other-rider', 'ana@example.test');
        $this->invite('admin', 'bor@example.test');
        $ofWorkshop = $this->invitation('ana@example.test');
        $ofBikeLog = $this->invitation('bor@example.test');

        foreach ([
            'rider' => [[$this->workshopPage().'/invite', 404], [self::USERS.'/invite', 403], [$ofWorkshop, 404], [$ofBikeLog, 404]],
            'admin' => [[$this->workshopPage().'/invite', 404], [$ofWorkshop, 404], [$ofBikeLog, 403]],
            'other-rider' => [[self::USERS.'/invite', 403], [$ofBikeLog, 404], [$ofWorkshop, 403], [$this->workshopPage().'/invite', 403]],
        ] as $who => $attempts) {
            $client = $this->browserInEnglish($who);
            foreach ($attempts as [$url, $status]) {
                // Where it is theirs to do, the token is missing.
                foreach (str_contains($url, '/invitation/') ? [$url.'/again', $url.'/withdraw'] : [$url] as $address) {
                    $client->request('POST', $address, ['email' => 'eva@example.test']);
                    self::assertSame($status, $client->getResponse()->getStatusCode(), $who.' '.$address);
                }
            }
        }
        $visitor = $this->browser(null);
        $visitor->request('POST', $this->workshopPage().'/invite', ['email' => 'eva@example.test']);
        self::assertStringContainsString('/login', (string) $visitor->getResponse()->headers->get('Location'));
        self::assertSame(2, $this->waiting());
        self::assertCount(0, $this->browserInEnglish('admin')->request('GET', str_replace('/dashboard/', '/admin/', $this->workshopPage()))->filter('.invited, .invitation'));
    }

    public function testSomebodySignedInIsLedOnFromAnInvitationThatIsNotForThem(): void
    {
        $ofBikeLog = $this->invite('admin', 'ana@example.test');
        $ofWorkshop = $this->invite('other-rider', 'ana@example.test');

        $rider = $this->browserInEnglish('rider');
        $rider->request('GET', $this->path($ofBikeLog));
        self::assertSame(['You are signed in already. This invitation is for somebody who has no account yet.'], $this->flashes($rider));
        $mechanic = $this->browserInEnglish('other-rider');
        $mechanic->request('GET', $this->path($ofWorkshop));
        self::assertSame(['This invitation is from your own workshop. It is for a client to open.'], $this->flashes($mechanic));
        self::assertSame(2, $this->waiting());
    }

    public function testADayHasTwentyInvitationsExceptForAnAdministrator(): void
    {
        foreach (['other-rider' => 20, 'admin' => 21] as $who => $most) {
            $client = $this->browserInEnglish($who);
            for ($time = 1; $time <= 20; ++$time) {
                $this->send($client, $who.$time.'@example.test');
            }
            $this->send($client, $who.'21@example.test');
            self::assertSame([$most === 21 ? 'The invitation to admin21@example.test is sent. It is valid for 14 days.' : 'You can send 20 invitations a day. Try again tomorrow.'], $this->flashes($client));
            self::assertSame($most, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM invitation WHERE email LIKE ?', [$who.'%']));
        }
    }

    public function testWhenItDoesNotLeaveNothingChanges(): void
    {
        $first = $this->invite('other-rider', 'ana@example.test');
        foreach (['other-rider' => 'Let the administrator know.', 'admin' => 'Details: 550 <b>no</b>'] as $who => $ending) {
            $client = $this->browserInEnglish($who);
            $client->disableReboot();
            $this->breakMail();
            foreach (['ana@example.test', 'bor@example.test'] as $address) {
                $this->send($client, $address);
                $said = $this->flashes($client)[0];
                self::assertStringStartsWith('The invitation was not sent:', $said);
                self::assertStringEndsWith($ending, $said);
            }
        }

        self::assertSame(1, $this->waiting());
        $this->open($this->browser(null), $first);
        self::assertResponseIsSuccessful('the link from before still works');
    }

    public function testWithoutAMailServerThereIsOnlyTheLink(): void
    {
        foreach (['other-rider' => $this->workshopPage(), 'admin' => self::USERS] as $who => $url) {
            $client = $this->browserInEnglish($who);
            $token = $this->form($client, $url)->filter('input[name="_token"]')->attr('value');
            // The page with the form has asked for the settings already: start the application anew.
            $client->getKernel()->shutdown();
            $client->getKernel()->boot();
            $client->disableReboot();
            static::getContainer()->set(MailSetup::class, new MailSetup('null://null', 'BikeLog <bikelog@example.test>'));
            $page = $client->request('GET', $url);
            self::assertCount(0, $page->filter('input[name="email"]'));
            $client->request('POST', $url.'/invite', ['_token' => $token, 'email' => 'ana@example.test']);
            self::assertSame([], $this->flashes($client));
        }
        self::assertSame(0, $this->waiting());
    }

    public function testTheDatabaseDoesNotHoldTheLink(): void
    {
        $email = $this->invite('admin', 'ana@example.test');
        $code = basename($this->path($email));
        $row = $this->entityManager()->getConnection()->fetchAssociative('SELECT * FROM invitation');
        self::assertStringNotContainsString($code, implode(' ', $row));
        $this->browser(null)->request('GET', '/invitation/'.$row['code_hash']);
        self::assertResponseStatusCodeSame(410);
    }

    public function testTheLinkStartsWithTheAddressOfTheServerAndNotWithThatOfTheRequest(): void
    {
        $sent = [];
        foreach (['https://bikelog.example.test/app', 'http://localhost'] as $address) {
            $client = $this->browserInEnglish('admin');
            $client->disableReboot();
            $container = static::getContainer();
            $mailer = $container->get(MailerInterface::class);
            $container->set(InvitationMailer::class, new InvitationMailer($mailer, $container->get(MailSetup::class), $container->get(LocaleSwitcher::class), $container->get('translator'), new ServerLinks($container->get('router'), $address)));
            $client->setServerParameter('HTTP_HOST', 'elsewhere.example.test');
            $this->send($client, 'ana@example.test');
            $sent[] = $this->sent()->getTextBody();
            self::assertStringStartsWith('http://elsewhere.example.test/', (string) $client->getCrawler()->getUri() ?: 'http://elsewhere.example.test/');
        }
        self::assertStringContainsString(': https://bikelog.example.test/app/invitation/', $sent[0]);
        self::assertStringNotContainsString('elsewhere', $sent[0]);
        self::assertStringContainsString(': http://elsewhere.example.test/invitation/', $sent[1], 'without an address of its own there is only the one of the request');
    }

    public function testTheEmailIsInTheLanguageOfWhoSendsIt(): void
    {
        $mechanic = $this->browser('other-rider');
        $mechanic->request('GET', '/dashboard?_locale=sl');
        $this->send($mechanic, 'ana@example.test');
        $email = $this->sent();
        self::assertSame('Fast Fix vas vabi v BikeLog', $email->getSubject());
        self::assertStringContainsString('Povezava deluje enkrat', $email->getTextBody());

        // Somebody who reads BikeLog in English already goes on doing so.
        $rider = $this->browserInEnglish('rider');
        self::assertSame('en', $rider->request('GET', $this->path($email))->filter('html')->attr('lang'));
    }

    private function invite(string $who, string $address): Email
    {
        $client = $this->browserInEnglish($who);
        $this->send($client, $address);
        $email = $this->sent();
        self::assertSame(['The invitation to '.$address.' is sent. It is valid for 14 days.'], $this->flashes($client));

        return $email;
    }

    /**
     * An administrator invites to BikeLog here, and the mechanic to the workshop.
     */
    private function send(KernelBrowser $client, string $address): void
    {
        $url = $client->getContainer()->get('security.token_storage')->getToken()?->getUser()?->getUserIdentifier() === 'admin' ? self::USERS : $this->workshopPage();
        $client->submit($this->form($client, $url)->form(['email' => $address]));
        self::assertResponseRedirects();
    }

    private function form(KernelBrowser $client, string $url): Crawler
    {
        return $client->request('GET', $url)->filter('#invitation form[action$="/invite"]');
    }

    private function sent(): Email
    {
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    private function path(Email $email): string
    {
        self::assertSame(1, preg_match('~https?://[^/\s]+(/invitation/[0-9a-f]{64})\s~', $email->getTextBody(), $found));
        self::assertStringContainsString($found[1], $email->getHtmlBody());

        return $found[1];
    }

    private function open(KernelBrowser $client, Email $email): Crawler
    {
        $page = $client->request('GET', $this->path($email));

        return $client->getResponse()->isRedirect() ? $client->followRedirect() : $page;
    }

    private function account(Crawler $page): \Symfony\Component\DomCrawler\Form
    {
        return $page->filter('form[name="new_account"]')->form([
            'new_account[username]' => 'ana',
            'new_account[firstName]' => 'Ana',
            'new_account[lastName]' => 'Novak',
            'new_account[password][first]' => self::PASSWORD,
            'new_account[password][second]' => self::PASSWORD,
        ]);
    }

    private function waiting(): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM invitation');
    }

    private function invitation(string $address): string
    {
        $invitation = $this->entityManager()->getRepository(Invitation::class)->findOneBy(['email' => $address]);
        self::assertInstanceOf(Invitation::class, $invitation);

        return '/dashboard/invitation/'.$invitation->getId();
    }

    private function workshopPage(): string
    {
        return '/dashboard/workshop/'.$this->workshop;
    }

    private function breakMail(): void
    {
        $mailer = new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw new TransportException('550 <b>no</b>');
            }
        };
        $container = static::getContainer();
        $container->set(InvitationMailer::class, new InvitationMailer($mailer, $container->get(MailSetup::class), $container->get(LocaleSwitcher::class), $container->get('translator'), new ServerLinks($container->get('router'), 'http://localhost')));
    }
}
