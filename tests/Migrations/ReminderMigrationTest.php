<?php

namespace App\Tests\Migrations;

/**
 * Reminders came after the service plans: an install gets two new tables and
 * nothing it already has is touched.
 */
class ReminderMigrationTest extends MigrationTestCase
{
    private const MIGRATION = 'DoctrineMigrations\\Version20261231000500';

    public function testTheTwoTablesAreAddedAsTheMappingsDescribeThem(): void
    {
        // What the mappings ask for, to compare with; then an install from before, without reminders.
        $this->createTablesFromMappings();
        $expected = $this->schema();
        $schemaManager = $this->connection()->createSchemaManager();
        $schemaManager->dropTable('reminder_event');
        $schemaManager->dropTable('reminder');
        self::assertNotContains('reminder', $this->applicationTables());
        $before = $this->applicationTables();

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--up' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        $added = array_values(array_diff($this->applicationTables(), $before));
        sort($added);
        self::assertSame(['reminder', 'reminder_event'], $added);
        $this->assertSameTables($expected, $this->schema());
    }

    public function testAnInstallThatAlreadyHasThemIsLeftAsItIs(): void
    {
        $this->createTablesFromMappings();
        $before = $this->schema();

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--up' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        $this->assertSameTables($before, $this->schema());
    }

    public function testUndoingItRemovesOnlyTheTwoTables(): void
    {
        $this->createTablesFromMappings();
        $before = $this->applicationTables();

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--down' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        $removed = array_values(array_diff($before, $this->applicationTables()));
        sort($removed);
        self::assertSame(['reminder', 'reminder_event'], $removed);
    }
}
