<?php

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Runs migrations through the console, the way an install or an update does,
 * against a database file that exists only for one test.
 */
abstract class MigrationTestCase extends KernelTestCase
{
    private const VERSIONS_TABLE = 'doctrine_migration_versions';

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

        self::bootKernel();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeDatabase();
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function console(array $input): ApplicationTester
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->run($input + ['--no-interaction' => true], ['interactive' => false]);

        return $tester;
    }

    /**
     * What the console printed, on one line: long messages are wrapped in a box.
     */
    protected function printed(ApplicationTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    protected function connection(): Connection
    {
        $connection = static::getContainer()->get('doctrine')->getConnection();
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    protected function schema(): Schema
    {
        return $this->connection()->createSchemaManager()->introspectSchema();
    }

    /**
     * Creates the tables the way installs did before migrations could: from the entity mappings.
     *
     * @param list<class-string> $entities all of them when empty
     */
    protected function createTablesFromMappings(array $entities = []): void
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $metadata = [] === $entities
            ? $entityManager->getMetadataFactory()->getAllMetadata()
            : array_map(static fn (string $entity) => $entityManager->getClassMetadata($entity), $entities);

        (new SchemaTool($entityManager))->createSchema($metadata);
    }

    /**
     * Makes the database look like one that was never migrated: installs made
     * before migrations could build a database have the tables and no history.
     */
    protected function forgetMigrations(): void
    {
        $this->connection()->executeStatement('DROP TABLE '.self::VERSIONS_TABLE);
        $this->restart();
    }

    /**
     * Starts the application again on the same database, the way the next
     * console command would: a migration that has run cannot run a second
     * time within one process.
     */
    protected function restart(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
    }

    /**
     * Starts the application again on an empty database.
     */
    protected function startOver(): void
    {
        self::ensureKernelShutdown();
        $this->removeDatabase();
        self::bootKernel();
    }

    /**
     * @return list<string>
     */
    protected function applicationTables(): array
    {
        $tables = array_values(array_diff(
            $this->connection()->createSchemaManager()->listTableNames(),
            [self::VERSIONS_TABLE]
        ));
        sort($tables);

        return $tables;
    }

    /**
     * @return list<string>
     */
    protected function recordedMigrations(): array
    {
        if (!$this->connection()->createSchemaManager()->tablesExist([self::VERSIONS_TABLE])) {
            return [];
        }

        return $this->connection()->fetchFirstColumn('SELECT version FROM '.self::VERSIONS_TABLE.' ORDER BY version');
    }

    /**
     * Fails unless the two schemas are the same, apart from the list of recorded migrations.
     */
    protected function assertSameTables(Schema $expected, Schema $actual): void
    {
        $diff = $this->connection()->createSchemaManager()->createComparator()->compareSchemas($expected, $actual);

        $created = array_map(static fn ($table): string => $table->getName(), $diff->getCreatedTables());
        self::assertSame([], array_values(array_diff($created, [self::VERSIONS_TABLE])), 'No table may be added.');
        self::assertSame([], array_map(static fn ($table): string => $table->getName(), $diff->getDroppedTables()), 'No table may be dropped.');
        self::assertSame([], array_map(static fn ($table): string => $table->getOldTable()->getName(), $diff->getAlteredTables()), 'No table may be altered.');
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
