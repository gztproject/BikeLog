<?php

namespace App\Tests\Migrations;

/**
 * Receipts add one table; nothing an install already has is touched.
 */
class ReceiptMigrationTest extends MigrationTestCase
{
    private const MIGRATION = 'DoctrineMigrations\\Version20270101000000';

    public function testTheTableIsAddedAsTheMappingsDescribeIt(): void
    {
        $this->createTablesFromMappings();
        $expected = $this->schema();
        $this->connection()->createSchemaManager()->dropTable('receipt');
        $before = $this->applicationTables();
        self::assertNotContains('receipt', $before);

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--up' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        self::assertSame(['receipt'], array_values(array_diff($this->applicationTables(), $before)));
        $this->assertSameTables($expected, $this->schema());
    }

    public function testAnInstallThatAlreadyHasItIsLeftAsItIs(): void
    {
        $this->createTablesFromMappings();
        $before = $this->schema();

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--up' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        $this->assertSameTables($before, $this->schema());
    }

    public function testUndoingItRemovesOnlyThatTable(): void
    {
        $this->createTablesFromMappings();
        $before = $this->applicationTables();

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--down' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        self::assertSame(['receipt'], array_values(array_diff($before, $this->applicationTables())));
    }
}
