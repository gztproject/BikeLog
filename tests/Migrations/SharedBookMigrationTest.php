<?php

namespace App\Tests\Migrations;

/**
 * The shared service book adds one table and two columns. It shares nothing by itself.
 */
class SharedBookMigrationTest extends MigrationTestCase
{
    private const MIGRATION = 'DoctrineMigrations\\Version20270102000000';

    public function testAnInstallFromBeforeGetsWhatTheMappingsDescribe(): void
    {
        $this->createTablesFromMappings();
        $expected = $this->schema();

        self::assertSame(0, $this->migrate('--down'));
        self::assertNotContains('vehicle_share', $this->applicationTables());
        self::assertFalse($this->schema()->getTable('workshop')->hasColumn('invite_code'));
        self::assertFalse($this->schema()->getTable('maintenance')->hasColumn('recorded_by_id'));

        self::assertSame(0, $this->migrate('--up'));
        $this->assertSameTables($expected, $this->schema());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM vehicle_share'));
    }

    public function testAnInstallThatAlreadyHasItIsLeftAsItIs(): void
    {
        $this->createTablesFromMappings();
        $before = $this->schema();

        self::assertSame(0, $this->migrate('--up'));
        $this->assertSameTables($before, $this->schema());
    }

    private function migrate(string $direction): int
    {
        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], $direction => true]);
        self::assertSame(0, $result->getStatusCode(), $this->printed($result));

        return $result->getStatusCode();
    }
}
