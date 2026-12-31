<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The starting point of the database.
 *
 * Up to release 0.0.15 a new install got its tables from "doctrine:schema:update",
 * and the migrations only described what changed afterwards. This migration creates
 * those same tables on an empty database, so that the migrations alone build one,
 * and the later ones change a new install exactly as they change an existing one.
 *
 * A database that already has the tables is left untouched.
 *
 * The tables below are a snapshot of that release. Never edit them to follow the
 * entity mappings: a change to the schema goes into a new migration.
 */
final class Version00000000000000 extends AbstractMigration
{
    private const TABLES = [
        'app_users',
        'bike',
        'maintenance',
        'maintenance_task',
        'manufacturer',
        'manufacturer_part',
        'model',
        'part',
        'refueling',
        'service_interval',
        'task',
        'workshop',
        'workshop_user',
    ];

    public function getDescription(): string
    {
        return 'Created the tables of an empty database.';
    }

    public function up(Schema $schema): void
    {
        $missing = array_values(array_filter(
            self::TABLES,
            static fn (string $table): bool => !$schema->hasTable($table)
        ));

        if ([] === $missing) {
            // Not skipIf(): a skipped migration is not recorded and would stay pending forever.
            $this->write('The tables already exist, nothing to create.');

            return;
        }

        $this->abortIf(
            count($missing) !== count(self::TABLES),
            sprintf(
                'The database has some of the tables but not all of them (missing: %s). Nothing was changed. Restore it from a backup, or empty it and run the migrations again.',
                implode(', ', $missing)
            )
        );

        $this->createTables($schema);
        $this->createForeignKeys($schema);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'Undoing the first migration would delete every table and all data in them. Drop the database instead if that is what you want.'
        );
    }

    private function createTables(Schema $schema): void
    {
        $table = $schema->createTable('app_users');
        $table->addColumn('id', 'uuid');
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('username', 'string', ['length' => 255]);
        $table->addColumn('first_name', 'string', ['length' => 255]);
        $table->addColumn('last_name', 'string', ['length' => 255]);
        $table->addColumn('password', 'string', ['length' => 255]);
        $table->addColumn('roles', 'array');
        $table->addColumn('email', 'string', ['length' => 255]);
        $table->addColumn('mobile', 'string', ['length' => 20, 'notnull' => false]);
        $table->addColumn('is_active', 'boolean');
        $table->addColumn('profile_picture_filename', 'string', ['length' => 255]);
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['created_by_id'], 'IDX_C2502824B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_C2502824896DBBDE');

        $table = $schema->createTable('bike');
        $table->addColumn('id', 'uuid');
        $table->addColumn('owner_id', 'uuid', ['notnull' => false]);
        $table->addColumn('model_id', 'uuid', ['notnull' => false]);
        $table->addColumn('last_refueling_id', 'uuid', ['notnull' => false]);
        $table->addColumn('last_maintenance_id', 'uuid', ['notnull' => false]);
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('nickname', 'string', ['length' => 255]);
        $table->addColumn('purchase_price', 'decimal', ['precision' => 8, 'scale' => 2]);
        $table->addColumn('purchase_odometer', 'integer');
        $table->addColumn('purchase_date', 'date');
        $table->addColumn('year', 'integer');
        $table->addColumn('vin', 'string', ['length' => 50]);
        $table->addColumn('fuel_tank_size', 'integer', ['notnull' => false]);
        $table->addColumn('picture_filename', 'string', ['length' => 255]);
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['owner_id'], 'IDX_4CBC37807E3C61F9');
        $table->addIndex(['model_id'], 'IDX_4CBC37807975B7E7');
        $table->addUniqueIndex(['last_refueling_id'], 'UNIQ_4CBC37801F09A7EF');
        $table->addUniqueIndex(['last_maintenance_id'], 'UNIQ_4CBC378098C50B38');
        $table->addIndex(['created_by_id'], 'IDX_4CBC3780B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_4CBC3780896DBBDE');

        $table = $schema->createTable('maintenance');
        $table->addColumn('id', 'uuid');
        $table->addColumn('workshop_id', 'uuid', ['notnull' => false]);
        $table->addColumn('bike_id', 'uuid', ['notnull' => false]);
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('date', 'date');
        $table->addColumn('odometer', 'integer');
        $table->addColumn('spent_time', 'decimal', ['precision' => 5, 'scale' => 2]);
        $table->addColumn('unspecified_costs', 'decimal', ['precision' => 5, 'scale' => 2]);
        $table->addColumn('comment', 'string', ['length' => 2048, 'notnull' => false]);
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['workshop_id'], 'IDX_2F84F8E91FDCE57C');
        $table->addIndex(['bike_id'], 'IDX_2F84F8E9D5A4816F');
        $table->addIndex(['created_by_id'], 'IDX_2F84F8E9B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_2F84F8E9896DBBDE');

        $table = $schema->createTable('maintenance_task');
        $table->addColumn('id', 'uuid');
        $table->addColumn('maintenance_id', 'uuid', ['notnull' => false]);
        $table->addColumn('task_id', 'uuid', ['notnull' => false]);
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('cost', 'decimal', ['precision' => 5, 'scale' => 2]);
        $table->addColumn('comment', 'string', ['length' => 2048, 'notnull' => false]);
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['maintenance_id'], 'IDX_9D6DBBE9F6C202BC');
        $table->addIndex(['task_id'], 'IDX_9D6DBBE98DB60186');
        $table->addIndex(['created_by_id'], 'IDX_9D6DBBE9B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_9D6DBBE9896DBBDE');

        $table = $schema->createTable('manufacturer');
        $table->addColumn('id', 'uuid');
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('name', 'string', ['length' => 255]);
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['created_by_id'], 'IDX_3D0AE6DCB03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_3D0AE6DC896DBBDE');

        $table = $schema->createTable('manufacturer_part');
        $table->addColumn('manufacturer_id', 'uuid');
        $table->addColumn('part_id', 'uuid');
        $table->setPrimaryKey(['manufacturer_id', 'part_id']);
        $table->addIndex(['manufacturer_id'], 'IDX_CC444109A23B42D');
        $table->addIndex(['part_id'], 'IDX_CC4441094CE34BEC');

        $table = $schema->createTable('model');
        $table->addColumn('id', 'uuid');
        $table->addColumn('manufacturer_id', 'uuid', ['notnull' => false]);
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('name', 'string', ['length' => 255]);
        $table->addColumn('alter_name', 'string', ['length' => 255]);
        $table->addColumn('displacement', 'integer');
        $table->addColumn('year_from', 'integer');
        $table->addColumn('year_to', 'integer');
        $table->addColumn('vin_ranges', 'array');
        $table->addColumn('fuel_tank_size', 'integer');
        $table->addColumn('picture_filename', 'string', ['length' => 255]);
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['manufacturer_id'], 'IDX_D79572D9A23B42D');
        $table->addIndex(['created_by_id'], 'IDX_D79572D9B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_D79572D9896DBBDE');

        $table = $schema->createTable('part');
        $table->addColumn('id', 'uuid');
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('name', 'string', ['length' => 255]);
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['created_by_id'], 'IDX_490F70C6B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_490F70C6896DBBDE');

        $table = $schema->createTable('refueling');
        $table->addColumn('id', 'uuid');
        $table->addColumn('bike_id', 'uuid', ['notnull' => false]);
        $table->addColumn('previous_refueling_id', 'uuid', ['notnull' => false]);
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('datetime', 'datetime');
        $table->addColumn('odometer', 'integer');
        $table->addColumn('fuel_quantity', 'decimal', ['precision' => 5, 'scale' => 2]);
        $table->addColumn('price', 'decimal', ['precision' => 5, 'scale' => 2]);
        $table->addColumn('is_tank_full', 'boolean');
        $table->addColumn('latitude', 'decimal', ['precision' => 9, 'scale' => 6, 'notnull' => false]);
        $table->addColumn('longitude', 'decimal', ['precision' => 9, 'scale' => 6, 'notnull' => false]);
        $table->addColumn('comment', 'string', ['length' => 2048, 'notnull' => false]);
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['bike_id'], 'IDX_5C524674D5A4816F');
        $table->addUniqueIndex(['previous_refueling_id'], 'UNIQ_5C524674BB2A9FF6');
        $table->addIndex(['created_by_id'], 'IDX_5C524674B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_5C524674896DBBDE');

        $table = $schema->createTable('service_interval');
        $table->addColumn('id', 'uuid');
        $table->addColumn('task_id', 'uuid', ['notnull' => false]);
        $table->addColumn('model_id', 'uuid', ['notnull' => false]);
        $table->addColumn('bike_id', 'uuid', ['notnull' => false]);
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('`interval`', 'integer');
        $table->addColumn('interval_type', 'integer');
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['task_id'], 'IDX_E0B0B4F68DB60186');
        $table->addIndex(['model_id'], 'IDX_E0B0B4F67975B7E7');
        $table->addIndex(['bike_id'], 'IDX_E0B0B4F6D5A4816F');
        $table->addIndex(['created_by_id'], 'IDX_E0B0B4F6B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_E0B0B4F6896DBBDE');

        $table = $schema->createTable('task');
        $table->addColumn('id', 'uuid');
        $table->addColumn('part_id', 'uuid', ['notnull' => false]);
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('name', 'string', ['length' => 255]);
        $table->addColumn('description', 'string', ['length' => 1024]);
        $table->addColumn('comment', 'string', ['length' => 2048, 'notnull' => false]);
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['part_id'], 'IDX_527EDB254CE34BEC');
        $table->addIndex(['created_by_id'], 'IDX_527EDB25B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_527EDB25896DBBDE');

        $table = $schema->createTable('workshop');
        $table->addColumn('id', 'uuid');
        $table->addColumn('owner_id', 'uuid', ['notnull' => false]);
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('name', 'string', ['length' => 255]);
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['owner_id'], 'IDX_9B6F02C47E3C61F9');
        $table->addIndex(['created_by_id'], 'IDX_9B6F02C4B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_9B6F02C4896DBBDE');

        $table = $schema->createTable('workshop_user');
        $table->addColumn('workshop_id', 'uuid');
        $table->addColumn('user_id', 'uuid');
        $table->setPrimaryKey(['workshop_id', 'user_id']);
        $table->addIndex(['workshop_id'], 'IDX_B714FF0E1FDCE57C');
        $table->addIndex(['user_id'], 'IDX_B714FF0EA76ED395');
    }

    /**
     * Added after all tables exist, because bikes, refuelings and maintenances refer to each other.
     */
    private function createForeignKeys(Schema $schema): void
    {
        $schema->getTable('app_users')->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_C2502824B03A8386');
        $schema->getTable('app_users')->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_C2502824896DBBDE');

        $schema->getTable('bike')->addForeignKeyConstraint('app_users', ['owner_id'], ['id'], [], 'FK_4CBC37807E3C61F9');
        $schema->getTable('bike')->addForeignKeyConstraint('model', ['model_id'], ['id'], [], 'FK_4CBC37807975B7E7');
        $schema->getTable('bike')->addForeignKeyConstraint('refueling', ['last_refueling_id'], ['id'], [], 'FK_4CBC37801F09A7EF');
        $schema->getTable('bike')->addForeignKeyConstraint('maintenance', ['last_maintenance_id'], ['id'], [], 'FK_4CBC378098C50B38');
        $schema->getTable('bike')->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_4CBC3780B03A8386');
        $schema->getTable('bike')->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_4CBC3780896DBBDE');

        $schema->getTable('maintenance')->addForeignKeyConstraint('workshop', ['workshop_id'], ['id'], [], 'FK_2F84F8E91FDCE57C');
        $schema->getTable('maintenance')->addForeignKeyConstraint('bike', ['bike_id'], ['id'], [], 'FK_2F84F8E9D5A4816F');
        $schema->getTable('maintenance')->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_2F84F8E9B03A8386');
        $schema->getTable('maintenance')->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_2F84F8E9896DBBDE');

        $schema->getTable('maintenance_task')->addForeignKeyConstraint('maintenance', ['maintenance_id'], ['id'], [], 'FK_9D6DBBE9F6C202BC');
        $schema->getTable('maintenance_task')->addForeignKeyConstraint('task', ['task_id'], ['id'], [], 'FK_9D6DBBE98DB60186');
        $schema->getTable('maintenance_task')->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_9D6DBBE9B03A8386');
        $schema->getTable('maintenance_task')->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_9D6DBBE9896DBBDE');

        $schema->getTable('manufacturer')->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_3D0AE6DCB03A8386');
        $schema->getTable('manufacturer')->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_3D0AE6DC896DBBDE');

        $schema->getTable('manufacturer_part')->addForeignKeyConstraint('manufacturer', ['manufacturer_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_CC444109A23B42D');
        $schema->getTable('manufacturer_part')->addForeignKeyConstraint('part', ['part_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_CC4441094CE34BEC');

        $schema->getTable('model')->addForeignKeyConstraint('manufacturer', ['manufacturer_id'], ['id'], [], 'FK_D79572D9A23B42D');
        $schema->getTable('model')->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_D79572D9B03A8386');
        $schema->getTable('model')->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_D79572D9896DBBDE');

        $schema->getTable('part')->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_490F70C6B03A8386');
        $schema->getTable('part')->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_490F70C6896DBBDE');

        $schema->getTable('refueling')->addForeignKeyConstraint('bike', ['bike_id'], ['id'], [], 'FK_5C524674D5A4816F');
        $schema->getTable('refueling')->addForeignKeyConstraint('refueling', ['previous_refueling_id'], ['id'], [], 'FK_5C524674BB2A9FF6');
        $schema->getTable('refueling')->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_5C524674B03A8386');
        $schema->getTable('refueling')->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_5C524674896DBBDE');

        $schema->getTable('service_interval')->addForeignKeyConstraint('task', ['task_id'], ['id'], [], 'FK_E0B0B4F68DB60186');
        $schema->getTable('service_interval')->addForeignKeyConstraint('model', ['model_id'], ['id'], [], 'FK_E0B0B4F67975B7E7');
        $schema->getTable('service_interval')->addForeignKeyConstraint('bike', ['bike_id'], ['id'], [], 'FK_E0B0B4F6D5A4816F');
        $schema->getTable('service_interval')->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_E0B0B4F6B03A8386');
        $schema->getTable('service_interval')->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_E0B0B4F6896DBBDE');

        $schema->getTable('task')->addForeignKeyConstraint('part', ['part_id'], ['id'], [], 'FK_527EDB254CE34BEC');
        $schema->getTable('task')->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_527EDB25B03A8386');
        $schema->getTable('task')->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_527EDB25896DBBDE');

        $schema->getTable('workshop')->addForeignKeyConstraint('app_users', ['owner_id'], ['id'], [], 'FK_9B6F02C47E3C61F9');
        $schema->getTable('workshop')->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_9B6F02C4B03A8386');
        $schema->getTable('workshop')->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_9B6F02C4896DBBDE');

        $schema->getTable('workshop_user')->addForeignKeyConstraint('workshop', ['workshop_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_B714FF0E1FDCE57C');
        $schema->getTable('workshop_user')->addForeignKeyConstraint('app_users', ['user_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_B714FF0EA76ED395');
    }
}
