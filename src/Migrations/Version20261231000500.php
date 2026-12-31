<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Reminders: what an owner wants to be told about a vehicle besides its service
 * plan, such as registration, the technical inspection and insurance.
 *
 *   - a reminder is due on a date, at an odometer reading, or both, and may come
 *     back every N months;
 *   - a reminder event is one time it was done, with what it cost.
 */
final class Version20261231000500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added reminders and the record of when they were done.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('reminder')) {
            $table = $schema->createTable('reminder');
            $table->addColumn('id', 'uuid');
            $table->addColumn('bike_id', 'uuid');
            $table->addColumn('created_by_id', 'uuid');
            $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
            $table->addColumn('title', 'string', ['length' => 255]);
            $table->addColumn('due_date', 'date_immutable', ['notnull' => false]);
            $table->addColumn('due_odometer', 'integer', ['notnull' => false]);
            $table->addColumn('repeat_months', 'integer', ['notnull' => false]);
            $table->addColumn('warn_days', 'integer', ['default' => 30]);
            $table->addColumn('notes', 'string', ['length' => 1024, 'notnull' => false]);
            $table->addColumn('completed_on', 'date_immutable', ['notnull' => false]);
            $table->addColumn('created_on', 'datetime');
            $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['bike_id'], 'IDX_40374F40D5A4816F');
            $table->addIndex(['created_by_id'], 'IDX_40374F40B03A8386');
            $table->addIndex(['updated_by_id'], 'IDX_40374F40896DBBDE');
            $table->addForeignKeyConstraint('bike', ['bike_id'], ['id'], [], 'FK_40374F40D5A4816F');
            $table->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_40374F40B03A8386');
            $table->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_40374F40896DBBDE');
        }

        if (!$schema->hasTable('reminder_event')) {
            $table = $schema->createTable('reminder_event');
            $table->addColumn('id', 'uuid');
            $table->addColumn('reminder_id', 'uuid');
            $table->addColumn('created_by_id', 'uuid');
            $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
            $table->addColumn('date', 'date_immutable');
            $table->addColumn('odometer', 'integer', ['notnull' => false]);
            $table->addColumn('cost', 'decimal', ['precision' => 10, 'scale' => 2]);
            $table->addColumn('notes', 'string', ['length' => 1024, 'notnull' => false]);
            $table->addColumn('created_on', 'datetime');
            $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['reminder_id'], 'IDX_790B6E17D987BE75');
            $table->addIndex(['created_by_id'], 'IDX_790B6E17B03A8386');
            $table->addIndex(['updated_by_id'], 'IDX_790B6E17896DBBDE');
            $table->addForeignKeyConstraint('reminder', ['reminder_id'], ['id'], [], 'FK_790B6E17D987BE75');
            $table->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_790B6E17B03A8386');
            $table->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_790B6E17896DBBDE');
        }
    }

    /**
     * Removes both tables, and with them every reminder and recorded cost.
     */
    public function down(Schema $schema): void
    {
        if ($schema->hasTable('reminder_event')) {
            $schema->dropTable('reminder_event');
        }

        if ($schema->hasTable('reminder')) {
            $schema->dropTable('reminder');
        }
    }
}
