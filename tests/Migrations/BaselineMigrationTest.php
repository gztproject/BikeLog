<?php

namespace App\Tests\Migrations;

use App\Entity\User\User;

/**
 * The first migration creates the tables of a new install, so that an empty
 * database can be built by migrations alone. On a database that already has
 * them, it must change nothing.
 */
class BaselineMigrationTest extends MigrationTestCase
{
    private const BASELINE = 'DoctrineMigrations\\Version00000000000000';

    private const TABLES = [
        'app_users',
        'bike',
        'maintenance',
        'maintenance_task',
        'manufacturer',
        'manufacturer_part',
        'model',
        'part',
        'refueling',
        'service_interval',
        'task',
        'workshop',
        'workshop_user',
    ];

    public function testAnEmptyDatabaseGetsEveryTable(): void
    {
        $result = $this->console(['command' => 'doctrine:migrations:migrate', 'version' => self::BASELINE]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        self::assertSame(self::TABLES, $this->applicationTables());
        self::assertSame([self::BASELINE], $this->recordedMigrations());

        $foreignKeys = 0;
        $schemaManager = $this->connection()->createSchemaManager();
        foreach (self::TABLES as $table) {
            $foreignKeys += count($schemaManager->listTableForeignKeys($table));
        }
        self::assertSame(42, $foreignKeys, 'Every relation between the tables is created too.');
    }

    public function testADatabaseThatAlreadyHasTheTablesIsLeftAsItIs(): void
    {
        // An install from before release 0.0.16: its tables, and no record of any migration.
        $this->console(['command' => 'doctrine:migrations:migrate', 'version' => self::BASELINE]);
        $this->forgetMigrations();
        self::assertSame(self::TABLES, $this->applicationTables());
        self::assertSame([], $this->recordedMigrations());
        $before = $this->schema();

        $result = $this->console(['command' => 'doctrine:migrations:migrate', 'version' => self::BASELINE]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        $this->assertSameTables($before, $this->schema());
        // Recorded, so that it is not offered again on every update.
        self::assertSame([self::BASELINE], $this->recordedMigrations());
    }

    public function testAHalfCreatedDatabaseIsRefusedAndNotTouched(): void
    {
        $this->createTablesFromMappings([User::class]);
        self::assertSame(['app_users'], $this->applicationTables());

        $result = $this->console(['command' => 'doctrine:migrations:migrate', 'version' => self::BASELINE]);

        self::assertNotSame(0, $result->getStatusCode());
        self::assertStringContainsString('some of the tables but not all of them', $this->printed($result));
        self::assertSame(['app_users'], $this->applicationTables());
        self::assertSame([], $this->recordedMigrations());
    }

    public function testItCannotBeUndone(): void
    {
        $this->console(['command' => 'doctrine:migrations:migrate', 'version' => self::BASELINE]);
        self::assertSame(self::TABLES, $this->applicationTables());

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::BASELINE], '--down' => true]);

        self::assertNotSame(0, $result->getStatusCode());
        self::assertStringContainsString('would delete every table', $this->printed($result));
        self::assertSame(self::TABLES, $this->applicationTables());
        self::assertSame([self::BASELINE], $this->recordedMigrations());
    }
}
