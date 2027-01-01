<?php

namespace App\Tests\Migrations;

/**
 * Stops at a pump get tables of their own; the refuellings are not touched.
 */
final class PumpStopMigrationTest extends MigrationTestCase
{
    private const STOPS = 'DoctrineMigrations\\Version20270106000000';
    private const PHOTOS = 'DoctrineMigrations\\Version20270107000000';

    public function testTheTablesAreTheOnesOfTheEntitiesAndCanBeTakenAway(): void
    {
        $this->createTablesFromMappings();
        $current = $this->schema();

        $this->execute(self::PHOTOS, '--down');
        self::assertNotContains('pump_photo', $this->applicationTables());
        self::assertContains('pump_stop', $this->applicationTables());

        $this->execute(self::STOPS, '--down');
        self::assertNotContains('pump_stop', $this->applicationTables());
        self::assertNotContains('pump_turn', $this->applicationTables());

        $this->execute(self::STOPS, '--up');
        $this->execute(self::PHOTOS, '--up');
        $this->assertSameTables($current, $this->schema());
    }

    private function execute(string $migration, string $direction): void
    {
        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [$migration], $direction => true]);
        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
    }
}
