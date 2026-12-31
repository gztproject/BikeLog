<?php

namespace App\Tests\Controller;

use App\Entity\User\CreateUserCommand;
use App\Entity\User\User;
use App\Update\UpdateRunner;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Cache\CacheInterface;

class UpdatePageTest extends WebTestCase
{
    private const PASSWORD = 'placeholder';

    private static string $databasePath;

    private KernelBrowser $client;

    private bool $channelReady = false;

    private bool $channelExisted = false;

    private ?string $channelBackup = null;

    public static function setUpBeforeClass(): void
    {
        self::$databasePath = sys_get_temp_dir().'/bikelog-update-page-test.sqlite';
        self::useSqliteDatabase();
        self::writeAssetStubs();
    }

    protected function setUp(): void
    {
        self::useSqliteDatabase();
        if (is_file(self::$databasePath)) {
            unlink(self::$databasePath);
        }
        parent::setUp();

        $this->client = static::createClient();
        $this->rebuildSchema();

        $path = $this->channelPath();
        $this->channelExisted = is_file($path);
        $this->channelBackup = $this->channelExisted ? (string) file_get_contents($path) : null;
        $this->channelReady = true;
    }

    protected function tearDown(): void
    {
        if ($this->channelReady) {
            $path = $this->channelPath();
            if ($this->channelExisted) {
                file_put_contents($path, (string) $this->channelBackup);
            } elseif (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function testAdminCanOpenTheUpdatePage(): void
    {
        $this->client->loginUser($this->createUser('update-admin', true));

        $this->client->request('GET', '/admin/update');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#admin-update-panel');
        $this->assertSelectorExists('[data-channel="stable"]');
        $this->assertSelectorExists('[data-channel="prerelease"]');
        $this->assertSelectorExists('[data-step="requirements"]');
        $this->assertSelectorExists('[data-step="cache"]');
        $this->assertSelectorNotExists('[data-step="uploads"]');
        $this->assertSelectorExists('.js-update-badge');
    }

    public function testThePageCanSayHowAnUpdateEnded(): void
    {
        $this->client->loginUser($this->createUser('update-admin-result', true));

        $crawler = $this->client->request('GET', '/admin/update');

        $this->assertResponseIsSuccessful();
        self::assertSame(
            ['requirements', 'fetch', 'preflight', 'backup', 'checkout', 'composer', 'frontend', 'migrate', 'cache'],
            $crawler->filter('.update-steps [data-step]')->each(static fn ($item): string => (string) $item->attr('data-step')),
            'The steps in the order Update.sh reports them.',
        );
        $this->assertSelectorExists('.js-update-result[hidden]');

        $panel = $crawler->filter('#admin-update-panel');
        foreach ([
            'data-start-failed-status' => '__STATUS__',
            'data-start-failed-hint' => 'Update.sh',
            'data-start-failed-forbidden' => null,
            'data-already-running' => null,
            'data-connection-lost' => 'var/log/update.log',
            'data-confirm' => '__VERSION__',
            'data-rolling-back' => null,
            'data-result-updated' => '__VERSION__',
            'data-result-unchanged' => '__VERSION__',
            'data-result-rolled-back' => '__STEP__',
            'data-result-rollback-failed' => '__STEP__',
            'data-result-migrations' => null,
            'data-result-backup' => 'var/update-backups',
            'data-result-no-backup' => null,
        ] as $attribute => $expected) {
            $text = (string) $panel->attr($attribute);
            self::assertNotSame('', $text, $attribute);
            self::assertDoesNotMatchRegularExpression('/^update\.[A-Za-z.]+$/', $text, $attribute.' is not translated.');
            if (null !== $expected) {
                self::assertStringContainsString($expected, $text, $attribute);
            }
        }
    }

    public function testUserCannotOpenThePageOrChangeTheChannel(): void
    {
        $this->client->loginUser($this->createUser('update-user', false));

        $this->client->request('GET', '/admin/update');
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/update/channel', [
            'channel' => 'prerelease',
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertChannelUnchanged();
    }

    public function testUnknownChannelIsRejected(): void
    {
        $this->client->loginUser($this->createUser('update-admin-channel', true));
        $token = $this->token();

        $this->client->request('POST', '/admin/update/channel', [
            'token' => $token,
            'channel' => 'beta',
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertChannelUnchanged();
    }

    public function testChannelChangeRequiresAValidTokenAndSavesTheChoice(): void
    {
        $this->client->loginUser($this->createUser('update-admin-save', true));

        $this->client->request('POST', '/admin/update/channel', [
            'channel' => 'prerelease',
        ]);
        $this->assertResponseStatusCodeSame(403);

        $token = $this->token();
        $this->client->request('POST', '/admin/update/channel', [
            'token' => $token,
            'channel' => 'prerelease',
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSame('prerelease', trim((string) file_get_contents($this->channelPath())));
    }

    public function testUpdateCannotStartOutsideProductionOrWithoutAToken(): void
    {
        // The real decision on where updates may run, with nothing behind it:
        // if that decision ever goes wrong, this test must fail, not update
        // the checkout it runs in or ask GitHub for a release.
        $runner = $this->useRunnerThatCannotStart();
        $this->offerRelease('99.0.0');
        $this->client->loginUser($this->createUser('update-admin-run', true));

        $this->client->request('POST', '/admin/update');
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/update', [
            'token' => $this->token(),
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('prod', (string) $this->client->getResponse()->getContent());
        self::assertSame([], $runner->started);
    }

    public function testASecondUpdateIsAnsweredWithConflictWhileOneIsRunning(): void
    {
        $runner = $this->useRunnerThatStartsNothing();
        $this->offerRelease('99.0.0');
        $this->client->loginUser($this->createUser('update-admin-conflict', true));
        $token = $this->token();

        $running = static::getContainer()->get(LockFactory::class)->createLock('admin-update', null);
        self::assertTrue($running->acquire());
        try {
            $this->client->request('POST', '/admin/update', ['token' => $token]);
        } finally {
            $running->release();
        }

        $this->assertResponseStatusCodeSame(409);
        self::assertSame(['error' => 'running'], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame([], $runner->started, 'Nothing was started while the lock was held.');
    }

    public function testTheLockIsGivenBackWhenThereIsNothingToInstall(): void
    {
        $this->useRunnerThatStartsNothing();
        $this->offerRelease(null);
        $this->client->loginUser($this->createUser('update-admin-nothing', true));
        $token = $this->token();

        // Twice: the first refusal must not leave the lock behind.
        foreach ([1, 2] as $attempt) {
            $this->client->request('POST', '/admin/update', ['token' => $token]);

            $this->assertResponseStatusCodeSame(400, 'Attempt '.$attempt);
            $this->assertStringContainsString('must be newer', (string) $this->client->getResponse()->getContent());
        }
    }

    public function testTheLockIsGivenBackWhenTheUpdateCannotBeStarted(): void
    {
        $runner = $this->useRunnerThatStartsNothing();
        $this->offerRelease('99.0.0');
        $this->client->loginUser($this->createUser('update-admin-broken', true));
        $token = $this->token();
        $this->client->catchExceptions(true);

        foreach ([1, 2] as $attempt) {
            $this->client->request('POST', '/admin/update', ['token' => $token]);

            $this->assertResponseStatusCodeSame(500, 'Attempt '.$attempt);
        }

        self::assertSame(['99.0.0', '99.0.0'], $runner->started, 'Both attempts got past the lock, for the offered release.');
    }

    /**
     * Lets the test environment get as far as starting an update, and records
     * instead of starting one. The same kernel then has to serve every request
     * of the test.
     */
    private function useRunnerThatStartsNothing(): UpdateRunner
    {
        $runner = new class extends UpdateRunner {
            /** @var list<string> */
            public array $started = [];

            public function __construct()
            {
            }

            public function isAllowed(): bool
            {
                return true;
            }

            public function createProcess(string $version): Process
            {
                $this->started[] = $version;

                throw new \LogicException('A test never starts Update.sh.');
            }
        };

        $this->client->disableReboot();
        static::getContainer()->set(UpdateRunner::class, $runner);

        return $runner;
    }

    /**
     * The runner as the application builds it, deciding by the environment
     * the test runs in, except that it has no script to start.
     */
    private function useRunnerThatCannotStart(): UpdateRunner
    {
        $environment = (string) static::getContainer()->getParameter('kernel.environment');
        $runner = new class($environment, sys_get_temp_dir().'/bikelog-no-such-install') extends UpdateRunner {
            /** @var list<string> */
            public array $started = [];

            public function createProcess(string $version): Process
            {
                $this->started[] = $version;

                throw new \LogicException('A test never starts Update.sh.');
            }
        };

        $this->client->disableReboot();
        static::getContainer()->set(UpdateRunner::class, $runner);

        return $runner;
    }

    /**
     * What the release check answers, so the test never asks GitHub.
     */
    private function offerRelease(?string $version): void
    {
        /** @var CacheInterface $cache */
        $cache = static::getContainer()->get('cache.app');
        $release = null === $version
            ? ['empty' => true]
            : ['version' => $version, 'url' => 'https://github.com/gztproject/BikeLog/releases/tag/'.$version, 'notes' => '', 'prerelease' => false];

        foreach (['stable', 'prerelease'] as $channel) {
            $cache->delete('app.update.release.'.$channel);
            $cache->get('app.update.release.'.$channel, static fn (): array => $release);
        }
    }

    private function token(): string
    {
        $crawler = $this->client->request('GET', '/admin/update');
        $this->assertResponseIsSuccessful();

        return (string) $crawler->filter('#admin-update-panel')->attr('data-update-token');
    }

    private function assertChannelUnchanged(): void
    {
        if ($this->channelExisted) {
            $this->assertSame($this->channelBackup, (string) file_get_contents($this->channelPath()));

            return;
        }

        $this->assertFileDoesNotExist($this->channelPath());
    }

    private function channelPath(): string
    {
        return dirname(__DIR__, 2).'/var/update-channel';
    }

    private function createUser(string $username, bool $administrator): User
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $migrator = $manager->getRepository(User::class)->findOneBy(['username' => 'db-migrator']);
        if (!$migrator instanceof User) {
            $migrator = $this->createMigrator();
            $manager->persist($migrator);
            $manager->flush();
        }

        $command = new CreateUserCommand();
        $command->username = $username;
        $command->firstName = 'Update';
        $command->lastName = 'Tester';
        $command->email = $username.'@example.test';
        $command->mobile = '';
        $command->password = self::PASSWORD;
        $command->isRoleAdmin = $administrator;
        $command->profilePictureFilename = '';

        $user = new User($command, $migrator, $hasher);
        $manager->persist($user);
        $manager->flush();

        return $user;
    }

    private function createMigrator(): User
    {
        $migrator = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $id = Uuid::uuid6();
        $this->writeProperty(User::class, $migrator, 'id', $id);
        $this->writeProperty(\App\Entity\Base\Base::class, $migrator, 'createdOn', new \DateTime());
        $this->writeProperty(\App\Entity\Base\Base::class, $migrator, 'createdBy', $migrator);
        $this->writeProperty(User::class, $migrator, 'username', 'db-migrator');
        $this->writeProperty(User::class, $migrator, 'firstName', 'Database');
        $this->writeProperty(User::class, $migrator, 'lastName', 'Migrator');
        $this->writeProperty(User::class, $migrator, 'password', '');
        $this->writeProperty(User::class, $migrator, 'roles', ['ROLE_USER']);
        $this->writeProperty(User::class, $migrator, 'email', 'db-migrator@example.test');
        $this->writeProperty(User::class, $migrator, 'mobile', '');
        $this->writeProperty(User::class, $migrator, 'isActive', false);
        $this->writeProperty(User::class, $migrator, 'profilePictureFilename', '');
        $this->writeProperty(User::class, $migrator, 'bikes', new \Doctrine\Common\Collections\ArrayCollection());
        $this->writeProperty(User::class, $migrator, 'workshops', new \Doctrine\Common\Collections\ArrayCollection());
        $this->writeProperty(User::class, $migrator, 'ownedWorkshops', new \Doctrine\Common\Collections\ArrayCollection());

        return $migrator;
    }

    private function writeProperty(string $class, object $object, string $property, mixed $value): void
    {
        $reflection = new \ReflectionProperty($class, $property);
        $reflection->setAccessible(true);
        $reflection->setValue($object, $value);
    }

    private function rebuildSchema(): void
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool = new SchemaTool($em);
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
    }

    private static function useSqliteDatabase(): void
    {
        $url = 'sqlite:///'.self::$databasePath;
        putenv('DATABASE_URL='.$url);
        $_ENV['DATABASE_URL'] = $url;
        $_SERVER['DATABASE_URL'] = $url;
    }

    private static function writeAssetStubs(): void
    {
        $buildDir = dirname(__DIR__, 2).'/public/build';
        if (!is_dir($buildDir)) {
            mkdir($buildDir, 0777, true);
        }
        file_put_contents($buildDir.'/entrypoints.json', json_encode(['entrypoints' => new \stdClass()]));
        file_put_contents($buildDir.'/manifest.json', json_encode(new \stdClass()));
    }
}
