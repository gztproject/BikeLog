<?php

namespace App\Tests\Command;

use App\Entity\User\User;
use App\Tests\Support\CatalogueWebTestCase;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The way into a new install: an administrator made on the server.
 */
class CreateAdminCommandTest extends CatalogueWebTestCase
{
    /** With a space at the end, which belongs to it. */
    private const PASSWORD = 'correct horse ';

    protected function setUp(): void
    {
        $this->enforceForeignKeys();
        parent::setUp();
    }

    public function testTheFirstAccountOfANewInstallCanSignInAndRunTheApp(): void
    {
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM app_users');

        $tester = $this->answer(['owner', 'Ana', 'Novak', 'owner@example.test', self::PASSWORD, self::PASSWORD]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringNotContainsString('correct horse', $tester->getDisplay());
        $owner = $this->user('owner');
        self::assertTrue($owner->isAdmin());
        self::assertTrue($owner->getCreatedBy()->getId()->equals($owner->getId()));

        $client = $this->browser(null);
        $page = $client->request('GET', '/login');
        $client->submit($page->filter('form')->form(['_username' => 'owner', '_password' => self::PASSWORD]));
        $client->followRedirect();
        $client->request('GET', '/admin/user');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'owner');
    }

    public function testWhatIsWrongIsAskedForAgain(): void
    {
        $tester = $this->answer([
            '', 'rider', 'second-admin',
            'Ana', '  ', 'Novak',
            'nowhere', 'ana@example.test',
            'short', 'long enough', 'something else', 'long enough', 'long enough',
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        foreach (['This cannot be empty.', 'already taken', 'not an email address', 'too short', 'not the same'] as $told) {
            self::assertStringContainsString($told, $tester->getDisplay());
        }
        $admin = $this->user('second-admin');
        self::assertSame(['Ana', 'Novak', 'ana@example.test'], [$admin->getFirstName(), $admin->getLastName(), $admin->getEmail()]);
        self::assertFalse($this->user('rider')->isAdmin());
    }

    public function testNothingIsSavedWhenItStopsHalfway(): void
    {
        $before = $this->entityManager()->getRepository(User::class)->count([]);

        try {
            $this->answer(['owner', 'Ana', 'Novak', 'owner@example.test', self::PASSWORD]);
            self::fail('The second password was not asked for.');
        } catch (MissingInputException) {
        }

        self::assertSame($before, $this->entityManager()->getRepository(User::class)->count([]));
    }

    public function testItAsksNothingWithoutADatabase(): void
    {
        $this->entityManager()->getConnection()->executeStatement('DROP TABLE app_users');

        $tester = $this->tester();
        $tester->setInputs(['owner']);
        try {
            $tester->execute([]);
            self::fail('There are no tables.');
        } catch (TableNotFoundException) {
            self::assertStringNotContainsString('Username', $tester->getDisplay());
        }
    }

    public function testItNeedsSomebodyToAnswer(): void
    {
        $tester = $this->tester();
        $tester->execute([], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('in a terminal', $tester->getDisplay());
    }

    /**
     * @param list<string> $answers
     */
    private function answer(array $answers): CommandTester
    {
        $tester = $this->tester();
        $tester->setInputs($answers);
        $tester->execute([]);

        return $tester;
    }

    private function tester(): CommandTester
    {
        return new CommandTester((new Application(static::getContainer()->get('kernel')))->find('app:create-admin'));
    }
}
