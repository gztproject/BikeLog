<?php

namespace App\Tests\Migrations;

/**
 * Invitations by email add one table; nothing an install already has is touched.
 */
class InvitationMigrationTest extends MigrationTestCase
{
    private const MIGRATION = 'DoctrineMigrations\\Version20270104000000';

    public function testTheTableIsAddedAsTheMappingsDescribeItAndTakenAway(): void
    {
        $this->createTablesFromMappings();
        $expected = $this->schema();
        $before = $this->applicationTables();

        $this->migrate('--down');
        self::assertSame(['invitation'], array_values(array_diff($before, $this->applicationTables())));

        $this->restart();
        $this->migrate('--up');
        $this->assertSameTables($expected, $this->schema());
    }

    public function testAnInstallThatAlreadyHasItIsLeftAsItIs(): void
    {
        $this->createTablesFromMappings();
        $before = $this->schema();

        $this->migrate('--up');
        $this->assertSameTables($before, $this->schema());
    }

    private function migrate(string $direction): void
    {
        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], $direction => true]);
        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
    }
}
