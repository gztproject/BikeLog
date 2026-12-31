<?php

namespace App\Tests\Controller\Maintenance;

use App\Entity\Bike\CreateBikeCommand;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\MaintenanceTask\CreateMaintenanceTaskCommand;
use App\Entity\Manufacturer\CreateManufacturerCommand;
use App\Entity\Model\CreateModelCommand;
use App\Entity\Model\Model;
use App\Entity\Task\CreateTaskCommand;
use App\Entity\Task\Task;
use App\Entity\User\CreateUserCommand;
use App\Entity\User\User;
use App\Entity\Workshop\CreateWorkshopCommand;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The maintenance list can be narrowed to a year or a date range with the filter above it.
 *
 * The filter sends the start and the end of the picked days as Unix timestamps in
 * the browser's timezone, while a maintenance only stores a calendar date. These
 * tests fail while the list cannot be filtered at all, and while a rider whose
 * browser is in another timezone than the server gets the neighbouring day too.
 */
class MaintenanceIndexFilterTest extends WebTestCase
{
    private const SERVICE_DATES = ['2025-12-31', '2026-01-01', '2026-06-15', '2026-12-31', '2027-01-01'];

    private string $databasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->databasePath = sys_get_temp_dir().'/bikelog-maintenance-index-filter.db';
        $this->removeDatabase();
        $databaseUrl = 'sqlite:///'.$this->databasePath;
        putenv('DATABASE_URL='.$databaseUrl);
        $_ENV['DATABASE_URL'] = $databaseUrl;
        $_SERVER['DATABASE_URL'] = $databaseUrl;
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeDatabase();
    }

    public function testUnfilteredListShowsEveryServiceNewestFirst(): void
    {
        $client = $this->signedInRiderWithServices();

        $crawler = $client->request('GET', '/dashboard/maintenance?_locale=en');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['1. 1. 2027', '31. 12. 2026', '15. 6. 2026', '1. 1. 2026', '31. 12. 2025'],
            $this->listedDates($crawler)
        );
    }

    /**
     * @dataProvider browserTimezones
     */
    public function testYearFilterListsExactlyThatYear(string $browserTimezone): void
    {
        $client = $this->signedInRiderWithServices();

        $crawler = $client->request('GET', '/dashboard/maintenance?'.http_build_query([
            'dateFrom' => $this->browserTimestamp('2026-01-01 00:00:00', $browserTimezone),
            'dateTo' => $this->browserTimestamp('2026-12-31 23:59:59', $browserTimezone),
            'year' => 2026,
            '_locale' => 'en',
        ]));

        self::assertResponseIsSuccessful();
        self::assertSame(['31. 12. 2026', '15. 6. 2026', '1. 1. 2026'], $this->listedDates($crawler));
    }

    /**
     * @dataProvider browserTimezones
     */
    public function testSingleDayRangeListsOnlyThatDay(string $browserTimezone): void
    {
        $client = $this->signedInRiderWithServices();

        $crawler = $client->request('GET', '/dashboard/maintenance?'.http_build_query([
            'dateFrom' => $this->browserTimestamp('2026-01-01 00:00:00', $browserTimezone),
            'dateTo' => $this->browserTimestamp('2026-01-01 23:59:59', $browserTimezone),
            '_locale' => 'en',
        ]));

        self::assertResponseIsSuccessful();
        self::assertSame(['1. 1. 2026'], $this->listedDates($crawler));
    }

    public function testOpenEndedRangesAreAccepted(): void
    {
        $client = $this->signedInRiderWithServices();

        $crawler = $client->request('GET', '/dashboard/maintenance?'.http_build_query([
            'dateFrom' => $this->browserTimestamp('2026-12-31 00:00:00', 'Europe/Ljubljana'),
            '_locale' => 'en',
        ]));
        self::assertResponseIsSuccessful();
        self::assertSame(['1. 1. 2027', '31. 12. 2026'], $this->listedDates($crawler));

        $crawler = $client->request('GET', '/dashboard/maintenance?'.http_build_query([
            'dateTo' => $this->browserTimestamp('2026-01-01 23:59:59', 'Europe/Ljubljana'),
            '_locale' => 'en',
        ]));
        self::assertResponseIsSuccessful();
        self::assertSame(['1. 1. 2026', '31. 12. 2025'], $this->listedDates($crawler));
    }

    /**
     * @return array<string, array{string}>
     */
    public function browserTimezones(): array
    {
        return [
            'east of UTC' => ['Europe/Ljubljana'],
            'UTC' => ['UTC'],
            'west of UTC' => ['America/New_York'],
            'far east of UTC' => ['Asia/Tokyo'],
        ];
    }

    private function browserTimestamp(string $localTime, string $timezone): int
    {
        return (new \DateTimeImmutable($localTime, new \DateTimeZone($timezone)))->getTimestamp();
    }

    /**
     * @return list<string>
     */
    private function listedDates(Crawler $crawler): array
    {
        return $crawler
            ->filter('table.maintenance-table tr.maintenance-main td:first-child strong')
            ->each(static fn (Crawler $cell): string => trim($cell->text()));
    }

    private function signedInRiderWithServices(): KernelBrowser
    {
        static::createClient();
        $this->seedRiderWithServices();

        self::ensureKernelShutdown();
        $client = static::createClient();
        $rider = $this->entityManager()->getRepository(User::class)->findOneBy(['username' => 'rider']);
        self::assertInstanceOf(User::class, $rider);
        $client->loginUser($rider);

        return $client;
    }

    private function seedRiderWithServices(): void
    {
        $entityManager = $this->entityManager();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertInstanceOf(UserPasswordHasherInterface::class, $hasher);

        $migrator = $this->createMigrator($entityManager);

        $userCommand = new CreateUserCommand();
        $userCommand->username = 'rider';
        $userCommand->firstName = 'Rider';
        $userCommand->lastName = 'Tester';
        $userCommand->email = 'rider@example.test';
        $userCommand->mobile = null;
        $userCommand->isRoleAdmin = false;
        $userCommand->password = 'placeholder';
        $userCommand->profilePictureFilename = '';
        $rider = new User($userCommand, $migrator, $hasher);
        $entityManager->persist($rider);

        $manufacturerCommand = new CreateManufacturerCommand();
        $manufacturerCommand->name = 'FilterMaker';
        $manufacturer = $rider->createManufacturer($manufacturerCommand);
        $entityManager->persist($manufacturer);

        $modelCommand = new CreateModelCommand();
        $modelCommand->name = 'FilterModel';
        $modelCommand->alterName = 'Std';
        $modelCommand->displacement = 600;
        $modelCommand->yearFrom = 2020;
        $modelCommand->yearTo = 2027;
        $modelCommand->vinRanges = [];
        $modelCommand->fuelTankSize = 14;
        $modelCommand->pictureFilename = '';
        $model = new Model($modelCommand, $manufacturer, $rider);
        $entityManager->persist($model);

        $workshopCommand = new CreateWorkshopCommand();
        $workshopCommand->name = 'Home garage';
        $workshop = $rider->createWorkshop($workshopCommand);
        $workshop->addClient($rider, $rider);
        $entityManager->persist($workshop);

        $taskCommand = new CreateTaskCommand();
        $taskCommand->name = 'Oil change';
        $taskCommand->description = 'Replace oil';
        $taskCommand->component = null;
        $taskCommand->comment = '';
        $task = new Task($taskCommand, $rider);
        $entityManager->persist($task);

        $bikeCommand = new CreateBikeCommand();
        $bikeCommand->model = $model;
        $bikeCommand->nickname = 'Filter bike';
        $bikeCommand->purchasePrice = 1000;
        $bikeCommand->purchaseOdometer = 0;
        $bikeCommand->purchaseDate = new \DateTime('2020-01-01');
        $bikeCommand->year = 2024;
        $bikeCommand->vin = 'FILTERVIN000001';
        $bikeCommand->fuelTanksize = 14;
        $bikeCommand->pictureFilename = '';
        $bike = $rider->createBike($bikeCommand);
        $entityManager->persist($bike);

        foreach (self::SERVICE_DATES as $index => $date) {
            $maintenanceCommand = new CreateMaintenanceCommand();
            $maintenanceCommand->workshop = $workshop;
            $maintenanceCommand->bike = $bike;
            $maintenanceCommand->date = new \DateTime($date);
            $maintenanceCommand->odometer = 1000 * ($index + 1);
            $maintenanceCommand->spentTime = 1;
            $maintenanceCommand->unspecifiedCosts = 0;
            $maintenance = $bike->createMaintenance($maintenanceCommand, $rider);

            $entryCommand = new CreateMaintenanceTaskCommand();
            $entryCommand->task = $task;
            $entryCommand->cost = 25;
            $entryCommand->comment = '';
            $entityManager->persist($maintenance->createMaintenanceTask($entryCommand, $rider));
            $entityManager->persist($maintenance);
        }

        $entityManager->flush();
    }

    private function createMigrator(EntityManagerInterface $entityManager): User
    {
        $migrator = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $this->writeProperty($migrator, 'id', Uuid::uuid6());
        $this->writeProperty($migrator, 'createdBy', $migrator);
        $this->writeProperty($migrator, 'createdOn', new \DateTime());
        $this->writeProperty($migrator, 'username', 'migrator');
        $this->writeProperty($migrator, 'firstName', 'Database');
        $this->writeProperty($migrator, 'lastName', 'Migrator');
        $this->writeProperty($migrator, 'password', 'placeholder');
        $this->writeProperty($migrator, 'roles', ['ROLE_USER']);
        $this->writeProperty($migrator, 'email', 'migrator@example.test');
        $this->writeProperty($migrator, 'mobile', null);
        $this->writeProperty($migrator, 'isActive', false);
        $this->writeProperty($migrator, 'profilePictureFilename', '');
        $this->writeProperty($migrator, 'bikes', new ArrayCollection());
        $this->writeProperty($migrator, 'workshops', new ArrayCollection());
        $this->writeProperty($migrator, 'ownedWorkshops', new ArrayCollection());

        $entityManager->persist($migrator);
        $entityManager->flush();

        return $migrator;
    }

    private function writeProperty(object $object, string $property, mixed $value): void
    {
        $reflection = new \ReflectionObject($object);
        while ($reflection instanceof \ReflectionClass && !$reflection->hasProperty($property)) {
            $reflection = $reflection->getParentClass();
        }

        $reflectionProperty = $reflection->getProperty($property);
        $reflectionProperty->setAccessible(true);
        $reflectionProperty->setValue($object, $value);
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function removeDatabase(): void
    {
        foreach ([$this->databasePath, $this->databasePath.'_test'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
