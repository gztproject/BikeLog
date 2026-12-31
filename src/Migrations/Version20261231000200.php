<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * First of three steps that replace parts, per-model tasks and service intervals
 * with one shared catalogue:
 *
 *   - a component is a part without a manufacturer; there is one list for everybody;
 *   - a task exists once, however many service plans use it, and can be translated;
 *   - a plan line says "every N km and/or every N months" for a model or one vehicle;
 *   - a vehicle has a kind (motorcycle, car) and no longer needs a model.
 *
 * This step only adds what is new, so nothing that exists is touched yet. The next
 * migration moves the data over and the one after it removes the old tables.
 */
final class Version20261231000200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added components, plan lines, task translations and the kind of a vehicle.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('component')) {
            $table = $schema->createTable('component');
            $table->addColumn('id', 'uuid');
            $table->addColumn('created_by_id', 'uuid');
            $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
            $table->addColumn('code', 'string', ['length' => 64, 'notnull' => false]);
            $table->addColumn('name', 'string', ['length' => 255]);
            $table->addColumn('translations', 'json', ['notnull' => false]);
            $table->addColumn('created_on', 'datetime');
            $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['code'], 'UNIQ_49FEA15777153098');
            $table->addIndex(['created_by_id'], 'IDX_49FEA157B03A8386');
            $table->addIndex(['updated_by_id'], 'IDX_49FEA157896DBBDE');
            $table->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_49FEA157B03A8386');
            $table->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_49FEA157896DBBDE');
        }

        if (!$schema->hasTable('plan_line')) {
            $table = $schema->createTable('plan_line');
            $table->addColumn('id', 'uuid');
            $table->addColumn('task_id', 'uuid');
            $table->addColumn('model_id', 'uuid', ['notnull' => false]);
            $table->addColumn('bike_id', 'uuid', ['notnull' => false]);
            $table->addColumn('created_by_id', 'uuid');
            $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
            $table->addColumn('distance', 'integer', ['notnull' => false]);
            $table->addColumn('months', 'integer', ['notnull' => false]);
            $table->addColumn('notes', 'string', ['length' => 1024, 'notnull' => false]);
            $table->addColumn('enabled', 'boolean', ['default' => true]);
            $table->addColumn('created_on', 'datetime');
            $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['task_id'], 'IDX_C4C278048DB60186');
            $table->addIndex(['model_id'], 'IDX_C4C278047975B7E7');
            $table->addIndex(['bike_id'], 'IDX_C4C27804D5A4816F');
            $table->addIndex(['created_by_id'], 'IDX_C4C27804B03A8386');
            $table->addIndex(['updated_by_id'], 'IDX_C4C27804896DBBDE');
            // A plan has one line per task. NULLs are distinct in a unique index, so
            // each index only binds the lines that belong to a model, or to a vehicle.
            $table->addUniqueIndex(['model_id', 'task_id'], 'uniq_plan_line_model_task');
            $table->addUniqueIndex(['bike_id', 'task_id'], 'uniq_plan_line_bike_task');
            $table->addForeignKeyConstraint('task', ['task_id'], ['id'], [], 'FK_C4C278048DB60186');
            $table->addForeignKeyConstraint('model', ['model_id'], ['id'], [], 'FK_C4C278047975B7E7');
            $table->addForeignKeyConstraint('bike', ['bike_id'], ['id'], [], 'FK_C4C27804D5A4816F');
            $table->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_C4C27804B03A8386');
            $table->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_C4C27804896DBBDE');
        }

        if ($schema->hasTable('task')) {
            $table = $schema->getTable('task');

            if (!$table->hasColumn('component_id')) {
                $table->addColumn('component_id', 'uuid', ['notnull' => false]);
                $table->addIndex(['component_id'], 'IDX_527EDB25E2ABAFFF');
                $table->addForeignKeyConstraint('component', ['component_id'], ['id'], [], 'FK_527EDB25E2ABAFFF');
            }

            if (!$table->hasColumn('code')) {
                $table->addColumn('code', 'string', ['length' => 64, 'notnull' => false]);
                $table->addUniqueIndex(['code'], 'UNIQ_527EDB2577153098');
            }

            if (!$table->hasColumn('translations')) {
                $table->addColumn('translations', 'json', ['notnull' => false]);
            }

            // The description used to repeat the name; it is optional now.
            if ($table->getColumn('description')->getNotnull()) {
                $table->modifyColumn('description', ['notnull' => false]);
            }
        }

        if ($schema->hasTable('bike') && !$schema->getTable('bike')->hasColumn('kind')) {
            // Every vehicle so far was entered as a motorcycle; a car is marked as
            // one on its service plan page.
            $schema->getTable('bike')->addColumn('kind', 'string', ['length' => 16, 'default' => 'motorcycle']);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'The shared catalogue cannot be undone step by step. Restore the database from the backup taken before the update.'
        );
    }
}
