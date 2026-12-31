<?php

namespace App\Tests\Migrations;

/**
 * Vehicles that were there before got a colour by their place in the garage.
 * The migration writes down the same ones, so that no vehicle changes colour.
 */
class VehicleColourMigrationTest extends MigrationTestCase
{
    private const MIGRATION = 'DoctrineMigrations\\Version20261231000700';

    public function testVehiclesKeepTheColoursTheyWereShownIn(): void
    {
        $this->createTablesFromMappings();
        $expected = $this->schema();
        $this->connection()->executeStatement('PRAGMA foreign_keys = OFF');
        $this->connection()->executeStatement('ALTER TABLE bike DROP COLUMN colour');
        // Eight of one owner and two of another, not stored in the order they were added; two were added at the same moment.
        foreach ([['c', 'first', 3], ['a', 'first', 1], ['h', 'first', 8], ['b', 'first', 2], ['y', 'second', 9], ['e', 'first', 4], ['d', 'first', 4],
            ['f', 'first', 6], ['g', 'first', 7], ['x', 'second', 5]] as [$id, $owner, $day]) {
            $this->addVehicle($id, $owner, sprintf('2024-01-%02d 10:00:00', $day));
        }

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--up' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        self::assertSame(
            ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6, 'g' => 1, 'h' => 2, 'x' => 1, 'y' => 2],
            array_map('intval', $this->connection()->fetchAllKeyValue('SELECT id, colour FROM bike ORDER BY id'))
        );
        $this->assertSameTables($expected, $this->schema());
    }

    public function testAnInstallThatAlreadyHasColoursKeepsThem(): void
    {
        $this->createTablesFromMappings();
        $this->connection()->executeStatement('PRAGMA foreign_keys = OFF');
        $this->addVehicle('a', 'first', '2024-01-01 10:00:00', ['colour' => 5]);
        $before = $this->schema();

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--up' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        self::assertSame(5, (int) $this->connection()->fetchOne('SELECT colour FROM bike'));
        $this->assertSameTables($before, $this->schema());
    }

    public function testUndoingItRemovesOnlyTheColour(): void
    {
        $this->createTablesFromMappings();
        $before = array_keys($this->schema()->getTable('bike')->getColumns());

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--down' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        self::assertSame(['colour'], array_values(array_diff($before, array_keys($this->schema()->getTable('bike')->getColumns()))));
    }

    /**
     * @param array<string, mixed> $more
     */
    private function addVehicle(string $id, string $owner, string $createdOn, array $more = []): void
    {
        $values = $more + ['id' => $id, 'owner_id' => $owner, 'created_on' => $createdOn];
        // Whatever else cannot be empty.
        foreach ($this->connection()->createSchemaManager()->introspectTable('bike')->getColumns() as $column) {
            if ($column->getNotnull() && $column->getDefault() === null && ! array_key_exists($column->getName(), $values)) {
                $values[$column->getName()] = '1';
            }
        }
        $this->connection()->insert('bike', $values);
    }
}
