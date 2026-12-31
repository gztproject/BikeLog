<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Second of the three steps to the shared catalogue: moves the data.
 *
 *   - Every part becomes a component and keeps its id. Parts with the same name
 *     become one component.
 *   - The seed import used to create a fresh copy of each task for every model, so
 *     "Replace engine oil" existed seven times. The copies of a task (same
 *     component, same name) are merged into the oldest one, and the service plans
 *     and the maintenance history that pointed at a copy now point at that one.
 *   - Every service interval becomes a plan line and keeps its id. A distance stays
 *     a distance; days, months and years become months.
 *   - The components and tasks the seed import created get their stable code and
 *     their Slovenian name. Names the import mangled ("CheckTension chain",
 *     " clutch fluid") are put right. Everything else keeps the name it has.
 *
 * Only rows are changed here, so on a failure the database rolls back to how it was.
 * The names and codes below are a snapshot: never edit them to follow the catalogue.
 */
final class Version20261231000300 extends AbstractMigration
{
    /** Old ServiceInterval::ABSOLUTE_DISTANCE and RELATIVE_DISTANCE; the code treated both as "every N km". */
    private const DISTANCE_TYPES = [0, 10];

    private const TYPE_DAYS = 20;

    private const TYPE_MONTHS = 30;

    private const TYPE_YEARS = 40;

    private const DAYS_PER_MONTH = 30.44;

    /** lower-case name => [code, name, Slovenian name] */
    private const COMPONENTS = [
        'engine oil' => ['engine_oil', 'Engine oil', 'Motorno olje'],
        'engine oil filter' => ['engine_oil_filter', 'Engine oil filter', 'Oljni filter'],
        'air filter' => ['air_filter', 'Air filter', 'Zračni filter'],
        'spark plug' => ['spark_plug', 'Spark plug', 'Vžigalne svečke'],
        'coolant' => ['coolant', 'Coolant', 'Hladilna tekočina'],
        'brake fluid' => ['brake_fluid', 'Brake fluid', 'Zavorna tekočina'],
        'clutch fluid' => ['clutch_fluid', 'Clutch fluid', 'Tekočina sklopke'],
        'secondary drive oil' => ['secondary_drive_oil', 'Secondary drive oil', 'Olje v kardanu'],
        'cable bowdens' => ['cable_bowdens', 'Cable bowdens', 'Bovdni'],
        'belt' => ['belt', 'Belt', 'Jermen'],
        'chain' => ['chain', 'Chain', 'Veriga'],
        'steering stem' => ['steering_stem', 'Steering stem', 'Ležaji krmila'],
        'valve' => ['valve', 'Valve', 'Ventili'],
        'battery' => ['battery', 'Battery', 'Akumulator'],
        'front tire' => ['front_tire', 'Front tire', 'Sprednja pnevmatika'],
        'rear tire' => ['rear_tire', 'Rear tire', 'Zadnja pnevmatika'],
        'front brake pads' => ['front_brake_pads', 'Front brake pads', 'Sprednje zavorne ploščice'],
        'rear brake pads' => ['rear_brake_pads', 'Rear brake pads', 'Zadnje zavorne ploščice'],
        'front suspension oil' => ['front_suspension_oil', 'Front suspension oil', 'Olje v vilicah'],
    ];

    /** lower-case name => [code, name, Slovenian name] */
    private const TASKS = [
        'replace engine oil' => ['replace_engine_oil', 'Replace engine oil', 'Menjava motornega olja'],
        'replace engine oil filter' => ['replace_engine_oil_filter', 'Replace engine oil filter', 'Menjava oljnega filtra'],
        'replace air filter' => ['replace_air_filter', 'Replace air filter', 'Menjava zračnega filtra'],
        'replace spark plug' => ['replace_spark_plug', 'Replace spark plug', 'Menjava vžigalnih svečk'],
        'replace coolant' => ['replace_coolant', 'Replace coolant', 'Menjava hladilne tekočine'],
        'replace brake fluid' => ['replace_brake_fluid', 'Replace brake fluid', 'Menjava zavorne tekočine'],
        'replace clutch fluid' => ['replace_clutch_fluid', 'Replace clutch fluid', 'Menjava tekočine sklopke'],
        'replace secondary drive oil' => ['replace_secondary_drive_oil', 'Replace secondary drive oil', 'Menjava olja v kardanu'],
        'lubricate cable bowdens' => ['lubricate_cable_bowdens', 'Lubricate cable bowdens', 'Mazanje bovdnov'],
        'check belt tension' => ['check_belt_tension', 'Check belt tension', 'Preverjanje napetosti jermena'],
        'replace belt' => ['replace_belt', 'Replace belt', 'Menjava jermena'],
        'check chain tension' => ['check_chain_tension', 'Check chain tension', 'Preverjanje napetosti verige'],
        'lubricate chain' => ['lubricate_chain', 'Lubricate chain', 'Mazanje verige'],
        'replace chain' => ['replace_chain', 'Replace chain', 'Menjava verige'],
        'repack steering stem' => ['repack_steering_stem', 'Repack steering stem', 'Mazanje ležajev krmila'],
        'check valve clearance' => ['check_valve_clearance', 'Check valve clearance', 'Preverjanje zračnosti ventilov'],
        'replace battery' => ['replace_battery', 'Replace battery', 'Menjava akumulatorja'],
        'replace front tire' => ['replace_front_tire', 'Replace front tire', 'Menjava sprednje pnevmatike'],
        'replace rear tire' => ['replace_rear_tire', 'Replace rear tire', 'Menjava zadnje pnevmatike'],
        'replace front brake pads' => ['replace_front_brake_pads', 'Replace front brake pads', 'Menjava sprednjih zavornih ploščic'],
        'replace rear brake pads' => ['replace_rear_brake_pads', 'Replace rear brake pads', 'Menjava zadnjih zavornih ploščic'],
        'replace front suspension oil' => ['replace_front_suspension_oil', 'Replace front suspension oil', 'Menjava olja v vilicah'],
    ];

    /**
     * What the seed import made of the camel-cased column names, and what was meant.
     */
    private const MANGLED_TASK_NAMES = [
        'checktension belt' => 'check belt tension',
        'checktension chain' => 'check chain tension',
        'checkclearance valve' => 'check valve clearance',
    ];

    public function getDescription(): string
    {
        return 'Moved parts, tasks and service intervals to the shared catalogue and merged the copies of each task.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('part') || !$schema->hasTable('service_interval') || !$schema->getTable('task')->hasColumn('part_id')) {
            $this->write('There are no parts or service intervals to move.');

            return;
        }

        $componentIdByPartId = $this->moveParts($schema);
        $taskIdByOldTaskId = $this->mergeTasks($schema, $componentIdByPartId);
        $this->moveServiceIntervals($schema, $taskIdByOldTaskId);

        // The copies can go now that nothing points at them any more.
        $this->addSql('DELETE FROM service_interval');
        foreach ($taskIdByOldTaskId as $oldTaskId => $taskId) {
            if ($oldTaskId !== $taskId) {
                $this->addSql('DELETE FROM task WHERE id = ?', [$oldTaskId]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'Merged tasks cannot be told apart again. Restore the database from the backup taken before the update.'
        );
    }

    /**
     * @return array<string, string> part id => component id
     */
    private function moveParts(Schema $schema): array
    {
        $existingIds = [];
        $usedCodes = [];
        if ($schema->hasTable('component')) {
            foreach ($this->connection->fetchAllAssociative('SELECT id, code FROM component') as $row) {
                $existingIds[(string) $row['id']] = true;
                if (null !== $row['code']) {
                    $usedCodes[$row['code']] = true;
                }
            }
        }

        $parts = $this->connection->fetchAllAssociative(
            'SELECT id, name, created_by_id, updated_by_id, created_on, updated_on FROM part ORDER BY created_on, id'
        );

        $componentIdByName = [];
        $componentIdByPartId = [];
        $created = 0;

        foreach ($parts as $part) {
            $partId = (string) $part['id'];
            [$code, $name, $slovenian] = $this->resolveName((string) $part['name'], self::COMPONENTS);
            $key = mb_strtolower($name);

            // A second part with the same name is the same component.
            if (isset($componentIdByName[$key])) {
                $componentIdByPartId[$partId] = $componentIdByName[$key];

                continue;
            }

            $componentIdByName[$key] = $partId;
            $componentIdByPartId[$partId] = $partId;

            if (isset($existingIds[$partId])) {
                continue;
            }

            if (null !== $code && isset($usedCodes[$code])) {
                $code = null;
            }
            if (null !== $code) {
                $usedCodes[$code] = true;
            }

            $this->addSql(
                'INSERT INTO component (id, created_by_id, updated_by_id, code, name, translations, created_on, updated_on) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$partId, $part['created_by_id'], $part['updated_by_id'], $code, $name, $this->translations($slovenian), $part['created_on'], $part['updated_on']]
            );
            ++$created;
        }

        $this->write(sprintf('%d parts become %d components.', count($parts), $created));

        return $componentIdByPartId;
    }

    /**
     * @param array<string, string> $componentIdByPartId
     *
     * @return array<string, string> task id => id of the task that stands for it from now on
     */
    private function mergeTasks(Schema $schema, array $componentIdByPartId): array
    {
        $usedCodes = [];
        if ($schema->getTable('task')->hasColumn('code')) {
            foreach ($this->connection->fetchFirstColumn('SELECT code FROM task WHERE code IS NOT NULL') as $code) {
                $usedCodes[$code] = true;
            }
        }

        $tasks = $this->connection->fetchAllAssociative(
            'SELECT id, part_id, name, description FROM task ORDER BY created_on, id'
        );

        // The oldest task of each (component, name) stays; the others are its copies.
        $groups = [];
        foreach ($tasks as $task) {
            [$code, $name, $slovenian] = $this->resolveName((string) $task['name'], self::TASKS, self::MANGLED_TASK_NAMES);
            $componentId = null === $task['part_id'] ? null : ($componentIdByPartId[(string) $task['part_id']] ?? null);
            $key = ($componentId ?? '').'|'.mb_strtolower($name);

            $description = trim((string) $task['description']);
            if (in_array(mb_strtolower($description), [mb_strtolower($name), mb_strtolower(trim((string) $task['name']))], true)) {
                // It only repeated the name.
                $description = '';
            }

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'id' => (string) $task['id'],
                    'componentId' => $componentId,
                    'code' => $code,
                    'name' => $name,
                    'slovenian' => $slovenian,
                    'description' => $description,
                    'copies' => [],
                ];

                continue;
            }

            $groups[$key]['copies'][] = (string) $task['id'];
            if ('' === $groups[$key]['description']) {
                $groups[$key]['description'] = $description;
            }
        }

        $taskIdByOldTaskId = [];
        $merged = 0;

        foreach ($groups as $group) {
            $code = $group['code'];
            if (null !== $code && isset($usedCodes[$code])) {
                $code = null;
            }
            if (null !== $code) {
                $usedCodes[$code] = true;
            }

            $this->addSql(
                'UPDATE task SET component_id = ?, code = ?, name = ?, translations = ?, description = ? WHERE id = ?',
                [$group['componentId'], $code, $group['name'], $this->translations($group['slovenian']), '' === $group['description'] ? null : $group['description'], $group['id']]
            );

            $taskIdByOldTaskId[$group['id']] = $group['id'];
            foreach ($group['copies'] as $copyId) {
                $taskIdByOldTaskId[$copyId] = $group['id'];
                $this->addSql('UPDATE maintenance_task SET task_id = ? WHERE task_id = ?', [$group['id'], $copyId]);
                ++$merged;
            }
        }

        $this->write(sprintf('%d tasks become %d: %d were copies of another one.', count($tasks), count($groups), $merged));

        return $taskIdByOldTaskId;
    }

    /**
     * @param array<string, string> $taskIdByOldTaskId
     */
    private function moveServiceIntervals(Schema $schema, array $taskIdByOldTaskId): void
    {
        $existingIds = [];
        if ($schema->hasTable('plan_line')) {
            foreach ($this->connection->fetchFirstColumn('SELECT id FROM plan_line') as $id) {
                $existingIds[(string) $id] = true;
            }
        }

        $interval = $this->connection->quoteIdentifier('interval');
        $intervals = $this->connection->fetchAllAssociative(
            'SELECT id, task_id, model_id, bike_id, '.$interval.' AS every, interval_type, created_by_id, updated_by_id, created_on, updated_on FROM service_interval ORDER BY created_on, id'
        );

        // One line per plan and task. Where a plan had the task twice (a distance
        // and a time limit entered separately, or two merged copies), the line
        // gets both limits, and the shorter one where they are of the same kind.
        $lines = [];
        $skipped = 0;

        foreach ($intervals as $row) {
            $taskId = $taskIdByOldTaskId[(string) $row['task_id']] ?? null;
            $every = (int) $row['every'];
            $type = (int) $row['interval_type'];
            $owner = null !== $row['model_id'] ? 'model:'.$row['model_id'] : (null !== $row['bike_id'] ? 'bike:'.$row['bike_id'] : null);

            if (null === $taskId || null === $owner || $every <= 0) {
                ++$skipped;

                continue;
            }

            $distance = null;
            $months = null;
            if (in_array($type, self::DISTANCE_TYPES, true)) {
                $distance = $every;
            } elseif (self::TYPE_DAYS === $type) {
                $months = max(1, (int) round($every / self::DAYS_PER_MONTH));
            } elseif (self::TYPE_MONTHS === $type) {
                $months = $every;
            } elseif (self::TYPE_YEARS === $type) {
                $months = $every * 12;
            } else {
                ++$skipped;

                continue;
            }

            $key = $owner.'|'.$taskId;
            if (!isset($lines[$key])) {
                $lines[$key] = ['row' => $row, 'taskId' => $taskId, 'distance' => null, 'months' => null];
            }

            if (null !== $distance) {
                $lines[$key]['distance'] = min($lines[$key]['distance'] ?? $distance, $distance);
            }
            if (null !== $months) {
                $lines[$key]['months'] = min($lines[$key]['months'] ?? $months, $months);
            }
        }

        $created = 0;
        foreach ($lines as $line) {
            $row = $line['row'];
            if (isset($existingIds[(string) $row['id']])) {
                continue;
            }

            $this->addSql(
                'INSERT INTO plan_line (id, task_id, model_id, bike_id, created_by_id, updated_by_id, distance, months, notes, enabled, created_on, updated_on) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, TRUE, ?, ?)',
                [
                    $row['id'],
                    $line['taskId'],
                    // A line belongs to a model or to one vehicle, never to both.
                    $row['model_id'],
                    null !== $row['model_id'] ? null : $row['bike_id'],
                    $row['created_by_id'],
                    $row['updated_by_id'],
                    $line['distance'],
                    $line['months'],
                    $row['created_on'],
                    $row['updated_on'],
                ]
            );
            ++$created;
        }

        $this->write(sprintf('%d service intervals become %d plan lines.', count($intervals), $created));
        if ($skipped > 0) {
            $this->warnIf(true, sprintf('%d service intervals had no task, no owner or no usable interval and were left out.', $skipped));
        }
    }

    /**
     * @param array<string, array{0: string, 1: string, 2: string}> $known
     * @param array<string, string>                                 $mangled
     *
     * @return array{0: ?string, 1: string, 2: ?string} code, name and Slovenian name
     */
    private function resolveName(string $name, array $known, array $mangled = []): array
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $name));
        $key = mb_strtolower($clean);
        $key = $mangled[$key] ?? $key;

        if (isset($known[$key])) {
            return $known[$key];
        }

        if ($clean !== $name && '' !== $clean) {
            // Stray spaces came from the seed import, which also lost the capital.
            $clean = mb_strtoupper(mb_substr($clean, 0, 1)).mb_substr($clean, 1);
        }

        return [null, '' === $clean ? $name : $clean, null];
    }

    private function translations(?string $slovenian): ?string
    {
        return null === $slovenian ? null : json_encode(['sl' => $slovenian], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
