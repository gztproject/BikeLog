<?php

namespace App\Tests\Migrations;

/**
 * Release 0.0.10 made the location of a refueling optional without a migration.
 * An install that was only ever updated through migrations still requires one,
 * and refuses a refueling from a rider who does not share their location.
 */
class OptionalRefuelingLocationMigrationTest extends MigrationTestCase
{
    private const MIGRATION = 'DoctrineMigrations\\Version20261231000100';

    public function testALocationThatIsStillRequiredBecomesOptionalAndRefuelingsAreKept(): void
    {
        $this->createTablesFromMappings();
        $this->requireALocation();
        $this->addRefueling('00000000-0000-6000-8000-000000000001', '46.056947', '14.505751');
        self::assertSame(['latitude' => true, 'longitude' => true], $this->locationIsRequired());

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--up' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        self::assertSame(['latitude' => false, 'longitude' => false], $this->locationIsRequired());

        $this->addRefueling('00000000-0000-6000-8000-000000000002', null, null);
        $kept = $this->connection()->fetchAllKeyValue('SELECT id, latitude FROM refueling ORDER BY id');
        self::assertCount(2, $kept);
        self::assertEqualsWithDelta(46.056947, (float) $kept['00000000-0000-6000-8000-000000000001'], 0.0000001);
        self::assertNull($kept['00000000-0000-6000-8000-000000000002']);
    }

    public function testAnInstallWhereTheLocationIsAlreadyOptionalIsNotChanged(): void
    {
        $this->createTablesFromMappings();
        $before = $this->schema();
        self::assertSame(['latitude' => false, 'longitude' => false], $this->locationIsRequired());

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--up' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        $this->assertSameTables($before, $this->schema());
    }

    /**
     * Puts the table into the state release 0.0.8 left it in.
     */
    private function requireALocation(): void
    {
        $schemaManager = $this->connection()->createSchemaManager();
        $current = $schemaManager->introspectTable('refueling');
        $required = clone $current;
        $required->modifyColumn('latitude', ['notnull' => true]);
        $required->modifyColumn('longitude', ['notnull' => true]);

        $schemaManager->alterTable($schemaManager->createComparator()->compareTables($current, $required));
    }

    /**
     * @return array{latitude: bool, longitude: bool}
     */
    private function locationIsRequired(): array
    {
        $table = $this->connection()->createSchemaManager()->introspectTable('refueling');

        return [
            'latitude' => $table->getColumn('latitude')->getNotnull(),
            'longitude' => $table->getColumn('longitude')->getNotnull(),
        ];
    }

    private function addRefueling(string $id, ?string $latitude, ?string $longitude): void
    {
        $this->connection()->insert('refueling', [
            'id' => $id,
            'created_by_id' => '00000000-0000-6000-8000-0000000000aa',
            'datetime' => '2021-08-16 12:00:00',
            'odometer' => 1000,
            'fuel_quantity' => '10.50',
            'price' => '15.20',
            'is_tank_full' => 1,
            'created_on' => '2021-08-16 12:00:00',
            'latitude' => $latitude,
            'longitude' => $longitude,
        ]);
    }
}
