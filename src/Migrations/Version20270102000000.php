<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The shared service book: which vehicles a workshop sees, the address it
 * gives to riders, and the services it recorded itself.
 *
 * Nothing is shared by this. A rider who only chose a workshop for a service
 * so far has never agreed to show it the rest of the book.
 */
final class Version20270102000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added sharing the service book of a vehicle with a workshop.';
    }

    public function up(Schema $schema): void
    {
        if (! $schema->hasTable('vehicle_share')) {
            $table = $schema->createTable('vehicle_share');
            $table->addColumn('id', 'uuid');
            $table->addColumn('bike_id', 'uuid');
            $table->addColumn('workshop_id', 'uuid');
            $table->addColumn('created_by_id', 'uuid');
            $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
            $table->addColumn('created_on', 'datetime');
            $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['bike_id', 'workshop_id'], 'uniq_vehicle_share');
            $table->addIndex(['bike_id'], 'IDX_8DA91DB6D5A4816F');
            $table->addIndex(['workshop_id'], 'IDX_8DA91DB61FDCE57C');
            $table->addIndex(['created_by_id'], 'IDX_8DA91DB6B03A8386');
            $table->addIndex(['updated_by_id'], 'IDX_8DA91DB6896DBBDE');
            $table->addForeignKeyConstraint('bike', ['bike_id'], ['id'], [], 'FK_8DA91DB6D5A4816F');
            $table->addForeignKeyConstraint('workshop', ['workshop_id'], ['id'], [], 'FK_8DA91DB61FDCE57C');
            $table->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_8DA91DB6B03A8386');
            $table->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_8DA91DB6896DBBDE');
        }

        $workshop = $schema->getTable('workshop');
        if (! $workshop->hasColumn('invite_code')) {
            $workshop->addColumn('invite_code', 'string', ['length' => 64, 'notnull' => false]);
            $workshop->addUniqueIndex(['invite_code'], 'UNIQ_9B6F02C46F21F112');
        }

        $maintenance = $schema->getTable('maintenance');
        if (! $maintenance->hasColumn('recorded_by_id')) {
            $maintenance->addColumn('recorded_by_id', 'uuid', ['notnull' => false]);
            $maintenance->addIndex(['recorded_by_id'], 'IDX_2F84F8E9D05A957B');
            $maintenance->addForeignKeyConstraint('workshop', ['recorded_by_id'], ['id'], [], 'FK_2F84F8E9D05A957B');
        }
    }

    /**
     * The services that workshops recorded stay. That they did is forgotten, and so is who shared what.
     */
    public function down(Schema $schema): void
    {
        $maintenance = $schema->getTable('maintenance');
        if ($maintenance->hasColumn('recorded_by_id')) {
            $maintenance->removeForeignKey('FK_2F84F8E9D05A957B');
            $maintenance->dropIndex('IDX_2F84F8E9D05A957B');
            $maintenance->dropColumn('recorded_by_id');
        }

        $workshop = $schema->getTable('workshop');
        if ($workshop->hasColumn('invite_code')) {
            $workshop->dropIndex('UNIQ_9B6F02C46F21F112');
            $workshop->dropColumn('invite_code');
        }

        if ($schema->hasTable('vehicle_share')) {
            $schema->dropTable('vehicle_share');
        }
    }
}
