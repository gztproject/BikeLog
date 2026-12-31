<?php

namespace App\Tests\Support;

use App\Entity\Bike\Bike;
use App\Entity\Bike\CreateBikeCommand;
use App\Entity\Component\Component;
use App\Entity\Component\CreateComponentCommand;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\MaintenanceTask\CreateMaintenanceTaskCommand;
use App\Entity\Manufacturer\CreateManufacturerCommand;
use App\Entity\Manufacturer\Manufacturer;
use App\Entity\Model\CreateModelCommand;
use App\Entity\Model\Model;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Refueling\Refueling;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderCommand;
use App\Entity\ServicePlan\PlanLine;
use App\Entity\ServicePlan\PlanLineCommand;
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
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * A database with an administrator and two riders, and helpers to put parts,
 * tasks, models and vehicles into it, for tests that click through the pages.
 */
abstract class CatalogueWebTestCase extends WebTestCase
{
    private string $databasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->databasePath = sys_get_temp_dir().'/bikelog-'.strtolower((new \ReflectionClass($this))->getShortName()).'.db';
        $this->removeDatabase();
        $databaseUrl = 'sqlite:///'.$this->databasePath;
        putenv('DATABASE_URL='.$databaseUrl);
        $_ENV['DATABASE_URL'] = $databaseUrl;
        $_SERVER['DATABASE_URL'] = $databaseUrl;

        static::createClient();
        $entityManager = $this->entityManager();
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $migrator = $this->createMigrator($entityManager);
        foreach (['admin' => true, 'rider' => false, 'other-rider' => false] as $username => $isAdmin) {
            $entityManager->persist($this->createAccount($migrator, $username, $isAdmin));
        }
        $entityManager->flush();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeDatabase();
        ForeignKeysMiddleware::$enforce = false;
    }

    /**
     * From here on the database refuses a row that points at nothing, the way
     * the servers the app runs on do. Call it first in setUp(), before the
     * database is opened.
     */
    protected function enforceForeignKeys(): void
    {
        ForeignKeysMiddleware::$enforce = true;
    }

    /**
     * A browser signed in as the user, reading the pages in English.
     */
    protected function browserInEnglish(string $username): KernelBrowser
    {
        $client = $this->browser($username);
        $client->request('GET', '/dashboard?_locale=en');
        self::assertResponseIsSuccessful();

        return $client;
    }

    /**
     * A refuelling on the vehicle, on a day given the way strtotime reads it.
     * It follows on from the latest one and fills the tank unless told otherwise.
     */
    protected function addRefueling(Bike $bike, string $date, int $odometer, float $litres = 10.0, bool $followsOn = true, bool $full = true): Refueling
    {
        $bike = $this->entityManager()->find(Bike::class, $bike->getId());
        $command = new CreateRefuelingCommand();
        $command->bike = $bike;
        $command->datetime = new \DateTime($date);
        $command->odometer = $odometer;
        $command->fuelQuantity = $litres;
        $command->price = 20;
        $command->isTankFull = $full;
        $command->isNotBreakingContinuum = $followsOn;
        $command->comment = '';

        $refueling = $bike->createRefueling($command, $bike->getOwner());
        $this->entityManager()->persist($refueling);
        $this->entityManager()->flush();

        return $refueling;
    }

    /**
     * A browser signed in as the given user, or signed out when null.
     */
    protected function browser(?string $username): KernelBrowser
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        if (null !== $username) {
            $client->loginUser($this->user($username));
        }

        return $client;
    }

    protected function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    protected function user(string $username): User
    {
        $user = $this->entityManager()->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    /**
     * The token the forms of a page carry, read from the page the way a browser has it.
     */
    protected function tokenFrom(KernelBrowser $client, string $url): string
    {
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="_token"]')->first()->attr('value');
        self::assertNotEmpty($token);

        return $token;
    }

    /**
     * The messages shown at the top of the page after a redirect.
     *
     * @return list<string>
     */
    protected function flashes(KernelBrowser $client): array
    {
        self::assertTrue($client->getResponse()->isRedirect(), 'Expected a redirect, got '.$client->getResponse()->getStatusCode().'.');
        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();

        return $crawler->filter('.messages .alert')->each(
            static fn ($alert): string => trim((string) preg_replace('/\s+/', ' ', str_replace('×', '', $alert->text())))
        );
    }

    protected function addComponent(string $name, array $translations = []): Component
    {
        $command = new CreateComponentCommand();
        $command->name = $name;
        $command->translations = $translations;

        return $this->save($this->user('admin')->createComponent($command));
    }

    protected function addTask(string $name, ?Component $component = null, array $translations = []): Task
    {
        $command = new CreateTaskCommand();
        $command->name = $name;
        $command->translations = $translations;
        $command->component = $component;

        return $this->save($this->user('admin')->createTask($command));
    }

    protected function addModel(string $name, string $manufacturerName = 'Maker'): Model
    {
        $entityManager = $this->entityManager();
        $manufacturer = $entityManager->getRepository(Manufacturer::class)->findOneBy(['name' => $manufacturerName]);
        if (null === $manufacturer) {
            $manufacturerCommand = new CreateManufacturerCommand();
            $manufacturerCommand->name = $manufacturerName;
            $manufacturer = $this->save($this->user('admin')->createManufacturer($manufacturerCommand));
        }

        $command = new CreateModelCommand();
        $command->name = $name;
        $command->alterName = '';
        $command->displacement = 600;
        $command->yearFrom = 2020;
        $command->yearTo = 2026;
        $command->vinRanges = [];
        $command->fuelTankSize = 14;
        $command->pictureFilename = '';

        return $this->save(new Model($command, $manufacturer, $this->user('admin')));
    }

    protected function addModelLine(Model $model, Task $task, ?int $distance, ?int $months = null): PlanLine
    {
        $command = new PlanLineCommand();
        $command->task = $task;
        $command->distance = $distance;
        $command->months = $months;

        return $this->save($model->createPlanLine($command, $this->user('admin')));
    }

    protected function addBike(string $owner, ?Model $model, string $nickname = 'Test bike'): Bike
    {
        $command = new CreateBikeCommand();
        $command->model = $model;
        $command->nickname = $nickname;
        $command->purchasePrice = 1000;
        $command->purchaseOdometer = 10000;
        $command->purchaseDate = new \DateTime('today -2 months');
        $command->year = 2024;
        $command->vin = '';
        $command->fuelTanksize = 14;
        $command->pictureFilename = '';

        return $this->save($this->user($owner)->createBike($command));
    }

    /**
     * Logs a service on the vehicle, in its owner's own garage.
     *
     * @param list<Task> $tasks
     */
    protected function addService(Bike $bike, string $date, int $odometer, array $tasks): void
    {
        $owner = $bike->getOwner();
        $workshopCommand = new CreateWorkshopCommand();
        $workshopCommand->name = 'Home garage';
        $workshop = $owner->createWorkshop($workshopCommand);
        $workshop->addClient($owner, $owner);
        $this->entityManager()->persist($workshop);

        $command = new CreateMaintenanceCommand();
        $command->workshop = $workshop;
        $command->bike = $bike;
        $command->date = new \DateTime($date);
        $command->odometer = $odometer;
        $command->spentTime = 1;
        $command->unspecifiedCosts = 0;
        $maintenance = $bike->createMaintenance($command, $owner);

        foreach ($tasks as $task) {
            $entry = new CreateMaintenanceTaskCommand();
            $entry->task = $task;
            $entry->cost = 10;
            $entry->comment = '';
            $this->entityManager()->persist($maintenance->createMaintenanceTask($entry, $owner));
        }

        $this->save($maintenance);
    }

    /**
     * A reminder on the vehicle, due on a day given the way strtotime reads it
     * ("today +10 days"), at an odometer reading, or both.
     */
    protected function addReminder(Bike $bike, string $title, ?string $due, ?int $dueOdometer = null, ?int $repeatMonths = null, int $warnDays = 30): Reminder
    {
        $bike = $this->entityManager()->find(Bike::class, $bike->getId());
        $command = new ReminderCommand();
        $command->title = $title;
        $command->dueDate = null === $due ? null : new \DateTimeImmutable($due);
        $command->dueOdometer = $dueOdometer;
        $command->repeatEvery = $repeatMonths;
        $command->repeatUnit = Reminder::UNIT_MONTHS;
        $command->warnDays = $warnDays;

        return $this->save($bike->createReminder($command, $bike->getOwner()));
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    protected function save(object $entity): object
    {
        $entityManager = $this->entityManager();
        $entityManager->persist($entity);
        $entityManager->flush();

        return $entity;
    }

    /**
     * Reads an entity again, as the next request would find it.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    protected function reload(string $class, object|string $id): ?object
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();

        return $entityManager->find($class, is_object($id) ? $id->getId() : $id);
    }

    private function createAccount(User $migrator, string $username, bool $isAdmin): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertInstanceOf(UserPasswordHasherInterface::class, $hasher);

        $command = new CreateUserCommand();
        $command->username = $username;
        $command->firstName = ucfirst($username);
        $command->lastName = 'Tester';
        $command->email = $username.'@example.test';
        $command->mobile = null;
        $command->isRoleAdmin = $isAdmin;
        $command->password = 'placeholder';
        $command->profilePictureFilename = '';

        return new User($command, $migrator, $hasher);
    }

    private function createMigrator(EntityManagerInterface $entityManager): User
    {
        $migrator = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
        foreach ([
            'id' => Uuid::uuid6(), 'createdBy' => $migrator, 'createdOn' => new \DateTime(), 'username' => 'migrator',
            'firstName' => 'Database', 'lastName' => 'Migrator', 'password' => 'placeholder', 'roles' => ['ROLE_USER'],
            'email' => 'migrator@example.test', 'mobile' => null, 'isActive' => false, 'profilePictureFilename' => '',
            'bikes' => new ArrayCollection(), 'workshops' => new ArrayCollection(), 'ownedWorkshops' => new ArrayCollection(),
        ] as $property => $value) {
            $reflection = new \ReflectionObject($migrator);
            while (!$reflection->hasProperty($property)) {
                $reflection = $reflection->getParentClass();
            }
            $reflectionProperty = $reflection->getProperty($property);
            $reflectionProperty->setAccessible(true);
            $reflectionProperty->setValue($migrator, $value);
        }

        $entityManager->persist($migrator);
        $entityManager->flush();

        return $migrator;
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
