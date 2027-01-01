<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stops at a pump, as they were entered: what the pump showed, and for which
 * vehicles one after another. They become refuellings, or wait until they can.
 */
final class Version20270106000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added stops at a pump, for refuellings entered without a connection and for several vehicles at once.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('pump_stop')) {
            return;
        }

        $stop = $schema->createTable('pump_stop');
        $stop->addColumn('id', 'uuid');
        $stop->addColumn('created_by_id', 'uuid');
        $stop->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $stop->addColumn('happened_on', 'datetime');
        $stop->addColumn('latitude', 'decimal', ['precision' => 9, 'scale' => 6, 'notnull' => false]);
        $stop->addColumn('longitude', 'decimal', ['precision' => 9, 'scale' => 6, 'notnull' => false]);
        $stop->addColumn('paid', 'decimal', ['precision' => 12, 'scale' => 2, 'notnull' => false]);
        $stop->addColumn('currency', 'string', ['length' => 3]);
        $stop->addColumn('euros', 'decimal', ['precision' => 10, 'scale' => 2, 'notnull' => false]);
        $stop->addColumn('comment', 'text');
        $stop->addColumn('is_waiting', 'boolean');
        $stop->addColumn('created_on', 'datetime');
        $stop->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $stop->setPrimaryKey(['id']);
        $stop->addIndex(['created_by_id']);
        $stop->addIndex(['updated_by_id']);
        $stop->addForeignKeyConstraint('app_users', ['created_by_id'], ['id']);
        $stop->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id']);

        $turn = $schema->createTable('pump_turn');
        $turn->addColumn('id', 'uuid');
        $turn->addColumn('stop_id', 'uuid');
        $turn->addColumn('position', 'smallint');
        $turn->addColumn('is_own', 'boolean');
        $turn->addColumn('bike_id', 'uuid', ['notnull' => false]);
        $turn->addColumn('name', 'string', ['length' => 100]);
        $turn->addColumn('odometer', 'integer', ['notnull' => false]);
        $turn->addColumn('reading', 'decimal', ['precision' => 7, 'scale' => 2, 'notnull' => false]);
        $turn->addColumn('is_tank_full', 'boolean');
        $turn->addColumn('follows_on', 'boolean');
        $turn->addColumn('refueling_id', 'uuid', ['notnull' => false]);
        $turn->setPrimaryKey(['id']);
        $turn->addIndex(['stop_id']);
        $turn->addIndex(['bike_id']);
        $turn->addUniqueIndex(['refueling_id']);
        $turn->addForeignKeyConstraint('pump_stop', ['stop_id'], ['id'], ['onDelete' => 'CASCADE']);
        $turn->addForeignKeyConstraint('bike', ['bike_id'], ['id'], ['onDelete' => 'SET NULL']);
        $turn->addForeignKeyConstraint('refueling', ['refueling_id'], ['id'], ['onDelete' => 'SET NULL']);
    }

    /**
     * The refuellings stay. What still waited is lost.
     */
    public function down(Schema $schema): void
    {
        $schema->dropTable('pump_turn');
        $schema->dropTable('pump_stop');
    }
}
