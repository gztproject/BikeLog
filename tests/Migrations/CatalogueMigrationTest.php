<?php

namespace App\Tests\Migrations;

use App\Catalogue\StandardCatalogue;

/**
 * Parts hung off manufacturers, every model had its own copy of every task,
 * and a service interval was a number with a type. Three migrations move that
 * to one list of components and tasks, and plan lines with kilometres and
 * months. Nothing that was logged may be lost on the way.
 */
class CatalogueMigrationTest extends MigrationTestCase
{
    private const BEFORE = 'DoctrineMigrations\\Version20261231000100';
    private const EXPAND = 'DoctrineMigrations\\Version20261231000200';
    private const MOVE = 'DoctrineMigrations\\Version20261231000300';
    private const CONTRACT = 'DoctrineMigrations\\Version20261231000400';

    private const USER = '00000000-0000-6000-8000-0000000000aa';

    private int $sequence = 0;

    public function testAnEmptyDatabaseEndsWithTheNewTablesOnly(): void
    {
        $result = $this->console(['command' => 'doctrine:migrations:migrate']);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        $tables = $this->applicationTables();
        self::assertContains('component', $tables);
        self::assertContains('plan_line', $tables);
        self::assertNotContains('part', $tables);
        self::assertNotContains('manufacturer_part', $tables);
        self::assertNotContains('service_interval', $tables);

        $taskColumns = $this->columns('task');
        self::assertContains('component_id', $taskColumns);
        self::assertContains('code', $taskColumns);
        self::assertContains('translations', $taskColumns);
        self::assertNotContains('part_id', $taskColumns);
        self::assertContains('kind', $this->columns('bike'));
        self::assertFalse($this->schema()->getTable('task')->getColumn('description')->getNotnull());
    }

    public function testPartsTasksAndIntervalsAreMovedAndTheCopiesOfATaskBecomeOne(): void
    {
        $seed = $this->seedAnInstallFromBeforeTheCatalogue();

        $this->restart();
        $result = $this->console(['command' => 'doctrine:migrations:migrate']);
        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        self::assertStringContainsString('6 tasks become 3: 3 were copies of another one.', $this->printed($result));

        // Components: one per part name, the standard ones with a code and a translation.
        $components = $this->connection()->fetchAllAssociativeIndexed('SELECT name, id, code, translations FROM component');
        self::assertSame(['Chain', 'Engine oil', 'Gasket'], $this->sorted(array_keys($components)));
        self::assertSame('engine_oil', $components['Engine oil']['code']);
        self::assertSame(['sl' => 'Motorno olje'], json_decode($components['Engine oil']['translations'], true));
        self::assertSame($seed['part']['Engine oil'], $components['Engine oil']['id'], 'a component keeps the id of its part');
        self::assertNull($components['Gasket']['code']);
        self::assertNull($components['Gasket']['translations']);

        // Tasks: the two models' copies are one task, and the mangled name is put right.
        $tasks = $this->connection()->fetchAllAssociativeIndexed(
            'SELECT t.name, t.id, t.code, t.description, t.translations, c.name AS component FROM task t LEFT JOIN component c ON c.id = t.component_id'
        );
        self::assertSame(['Check chain tension', 'Miscellaneous', 'Replace engine oil'], $this->sorted(array_keys($tasks)));
        self::assertSame($seed['task']['A oil'], $tasks['Replace engine oil']['id'], 'the oldest copy stays');
        self::assertSame('replace_engine_oil', $tasks['Replace engine oil']['code']);
        self::assertSame('Engine oil', $tasks['Replace engine oil']['component']);
        self::assertNull($tasks['Replace engine oil']['description'], 'a description that repeated the name is dropped');
        self::assertSame(['sl' => 'Preverjanje napetosti verige'], json_decode($tasks['Check chain tension']['translations'], true));
        self::assertSame('Chain', $tasks['Check chain tension']['component']);
        self::assertNull($tasks['Miscellaneous']['component']);
        self::assertNull($tasks['Miscellaneous']['code']);
        self::assertSame('Whatever has no task of its own', $tasks['Miscellaneous']['description']);

        // History: every entry is still there, with its cost, and points at the task that stayed.
        $history = $this->connection()->fetchAllAssociativeIndexed(
            'SELECT mt.id, mt.cost, t.name FROM maintenance_task mt JOIN task t ON t.id = mt.task_id'
        );
        self::assertCount(3, $history);
        self::assertSame('Replace engine oil', $history[$seed['entry']['oil on B copy']]['name']);
        self::assertSame(45.0, (float) $history[$seed['entry']['oil on B copy']]['cost']);
        self::assertSame('Check chain tension', $history[$seed['entry']['chain']]['name']);
        self::assertSame(1234.56, (float) $history[$seed['entry']['misc']]['cost']);

        // Plan lines: kilometres and months of the same task are one line.
        $lines = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT l.id, l.model_id, l.bike_id, l.distance, l.months, l.enabled, t.name FROM plan_line l JOIN task t ON t.id = l.task_id'
        ) as $line) {
            $owner = null !== $line['model_id'] ? array_search($line['model_id'], $seed['model'], true) : 'bike';
            $lines[$owner][$line['name']] = [
                null === $line['distance'] ? null : (int) $line['distance'],
                null === $line['months'] ? null : (int) $line['months'],
            ];
            self::assertSame(1, (int) $line['enabled']);
        }
        self::assertSame(
            [
                'A' => ['Check chain tension' => [1000, null], 'Replace engine oil' => [6000, 12]],
                'B' => ['Check chain tension' => [null, 3], 'Replace engine oil' => [8000, null]],
                'bike' => ['Replace engine oil' => [4000, null]],
            ],
            $this->sortedDeep($lines)
        );
        self::assertSame(
            $seed['interval']['bike oil'],
            $this->connection()->fetchOne('SELECT id FROM plan_line WHERE bike_id IS NOT NULL'),
            'a plan line keeps the id of its service interval'
        );

        self::assertSame(['motorcycle'], $this->connection()->fetchFirstColumn('SELECT DISTINCT kind FROM bike'));
        self::assertNotContains('part', $this->applicationTables());
        self::assertNotContains('part_id', $this->columns('task'));
    }

    /**
     * A development database that was brought up to date with
     * "doctrine:schema:update" has the new tables already and none of the old.
     *
     * @dataProvider catalogueMigrations
     */
    public function testADatabaseThatAlreadyHasTheNewTablesIsLeftAsItIs(string $migration): void
    {
        $this->createTablesFromMappings();
        $this->connection()->insert('component', ['id' => $this->id(), 'created_by_id' => self::USER, 'name' => 'Chain', 'created_on' => '2026-01-01 10:00:00']);
        $before = $this->schema();

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [$migration], '--up' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        $this->assertSameTables($before, $this->schema());
        self::assertSame(['Chain'], $this->connection()->fetchFirstColumn('SELECT name FROM component'));
    }

    /**
     * @dataProvider catalogueMigrations
     */
    public function testItCannotBeUndone(string $migration): void
    {
        $this->console(['command' => 'doctrine:migrations:migrate']);
        $before = $this->schema();

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [$migration], '--down' => true]);

        self::assertNotSame(0, $result->getStatusCode());
        $this->assertSameTables($before, $this->schema());
        self::assertContains($migration, $this->recordedMigrations());
    }

    /**
     * @return array<string, array{string}>
     */
    public function catalogueMigrations(): array
    {
        return ['new tables' => [self::EXPAND], 'data move' => [self::MOVE], 'old tables removed' => [self::CONTRACT]];
    }

    /**
     * The data move gives the parts and tasks it recognises the codes of the
     * standard catalogue, so that "add the standard parts and tasks" finds
     * them later and adds nothing twice. That only works while the two lists
     * agree.
     */
    public function testTheCodesTheDataMoveHandsOutAreTheOnesOfTheStandardCatalogue(): void
    {
        $catalogue = new StandardCatalogue();
        $migration = new \ReflectionClass(self::MOVE);

        foreach (['COMPONENTS' => $catalogue->getComponents(), 'TASKS' => $catalogue->getTasks()] as $constant => $standard) {
            $frozen = [];
            foreach ($migration->getConstant($constant) as [$code, $name, $slovenian]) {
                $frozen[$code] = ['name' => $name, 'sl' => $slovenian];
            }

            $current = [];
            foreach ($standard as $code => $entry) {
                $current[$code] = ['name' => $entry['name'], 'sl' => $entry['translations']['sl'] ?? null];
            }

            ksort($frozen);
            ksort($current);
            self::assertSame($current, $frozen, $constant.' of the migration and the standard catalogue have drifted apart.');
        }
    }

    /**
     * Two models, each with its own copy of every task, the way the seed
     * import and the old plan editor made them.
     *
     * @return array{part: array<string, string>, model: array<string, string>, task: array<string, string>, interval: array<string, string>, entry: array<string, string>}
     */
    private function seedAnInstallFromBeforeTheCatalogue(): array
    {
        $result = $this->console(['command' => 'doctrine:migrations:migrate', 'version' => self::BEFORE]);
        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        self::assertContains('service_interval', $this->applicationTables());

        $this->add('app_users', [
            'id' => self::USER, 'username' => 'rider', 'first_name' => 'Test', 'last_name' => 'Rider', 'password' => 'x',
            'roles' => 'a:0:{}', 'email' => 'rider@example.test', 'is_active' => 1, 'profile_picture_filename' => '',
        ]);
        $maker = $this->add('manufacturer', ['name' => 'Maker']);

        $part = [];
        foreach (['Engine oil', 'Chain', 'Gasket'] as $name) {
            $part[$name] = $this->add('part', ['name' => $name]);
            $this->connection()->insert('manufacturer_part', ['manufacturer_id' => $maker, 'part_id' => $part[$name]]);
        }

        $model = [];
        foreach (['A', 'B'] as $name) {
            $model[$name] = $this->add('model', [
                'manufacturer_id' => $maker, 'name' => $name, 'alter_name' => '', 'displacement' => 600, 'year_from' => 2000,
                'year_to' => 2010, 'vin_ranges' => 'a:0:{}', 'fuel_tank_size' => '13.5', 'picture_filename' => '',
            ]);
        }

        $task = [
            'A oil' => $this->add('task', ['part_id' => $part['Engine oil'], 'name' => 'Replace engine oil', 'description' => 'Replace engine oil']),
            'A chain' => $this->add('task', ['part_id' => $part['Chain'], 'name' => 'CheckTension chain', 'description' => 'CheckTension chain']),
            'B oil' => $this->add('task', ['part_id' => $part['Engine oil'], 'name' => 'Replace engine oil', 'description' => 'Replace engine oil']),
            // Put right by hand on one model only.
            'B chain' => $this->add('task', ['part_id' => $part['Chain'], 'name' => 'Check chain tension', 'description' => 'Check chain tension']),
            'B oil again' => $this->add('task', ['part_id' => $part['Engine oil'], 'name' => ' replace  engine oil', 'description' => '']),
            'misc' => $this->add('task', ['part_id' => null, 'name' => 'Miscellaneous', 'description' => 'Whatever has no task of its own']),
        ];

        $bike = $this->add('bike', [
            'owner_id' => self::USER, 'model_id' => $model['A'], 'nickname' => '', 'purchase_price' => '3000.00', 'purchase_odometer' => 20000,
            'purchase_date' => '2020-03-01', 'year' => 2005, 'vin' => '', 'picture_filename' => '',
        ]);

        $interval = [
            'A oil km' => $this->addInterval($task['A oil'], $model['A'], null, 6000, 10),
            'A oil yearly' => $this->addInterval($task['A oil'], $model['A'], null, 1, 40),
            'A chain' => $this->addInterval($task['A chain'], $model['A'], null, 1000, 0),
            'B oil' => $this->addInterval($task['B oil'], $model['B'], null, 9000, 10),
            'B oil again' => $this->addInterval($task['B oil again'], $model['B'], null, 8000, 10),
            'B chain' => $this->addInterval($task['B chain'], $model['B'], null, 90, 20),
            'B nothing' => $this->addInterval($task['misc'], $model['B'], null, 0, 10),
            'bike oil' => $this->addInterval($task['B oil'], null, $bike, 4000, 10),
        ];

        $workshop = $this->add('workshop', ['owner_id' => self::USER, 'name' => 'Garage']);
        $maintenance = $this->add('maintenance', [
            'workshop_id' => $workshop, 'bike_id' => $bike, 'date' => '2022-05-02', 'odometer' => 29500, 'spent_time' => '1.50', 'unspecified_costs' => '0.00',
        ]);
        $entry = [
            'oil on B copy' => $this->add('maintenance_task', ['maintenance_id' => $maintenance, 'task_id' => $task['B oil'], 'cost' => '45.00']),
            'chain' => $this->add('maintenance_task', ['maintenance_id' => $maintenance, 'task_id' => $task['A chain'], 'cost' => '0.00']),
            'misc' => $this->add('maintenance_task', ['maintenance_id' => $maintenance, 'task_id' => $task['misc'], 'cost' => '1234.56']),
        ];

        return compact('part', 'model', 'task', 'interval', 'entry');
    }

    private function addInterval(string $task, ?string $model, ?string $bike, int $every, int $type): string
    {
        $id = $this->id();
        $connection = $this->connection();
        $connection->executeStatement(
            'INSERT INTO service_interval (id, created_by_id, task_id, model_id, bike_id, '.$connection->quoteIdentifier('interval').', interval_type, created_on) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, self::USER, $task, $model, $bike, $every, $type, $this->moment()]
        );

        return $id;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function add(string $table, array $row): string
    {
        $row += ['id' => $this->id(), 'created_by_id' => self::USER, 'created_on' => $this->moment()];
        $this->connection()->insert($table, $row);

        return $row['id'];
    }

    private function id(): string
    {
        return sprintf('00000000-0000-6000-8000-%012x', ++$this->sequence);
    }

    /**
     * Later rows are newer: the data move keeps the oldest copy of a task.
     */
    private function moment(): string
    {
        return date('Y-m-d H:i:s', strtotime('2021-08-01 10:00:00') + $this->sequence * 60);
    }

    /**
     * @return list<string>
     */
    private function columns(string $table): array
    {
        return array_map(
            static fn ($column): string => strtolower($column->getName()),
            array_values($this->connection()->createSchemaManager()->listTableColumns($table))
        );
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * @param array<string, array<string, mixed>> $values
     *
     * @return array<string, array<string, mixed>>
     */
    private function sortedDeep(array $values): array
    {
        ksort($values);
        foreach ($values as &$inner) {
            ksort($inner);
        }

        return $values;
    }
}
