<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Photos that were taken at a pump, to enter the figures from later. The files
 * are in data/pump-photos.
 */
final class Version20270107000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added photos to stops at a pump.';
    }

    public function up(Schema $schema): void
    {
        $stop = $schema->getTable('pump_stop');
        if (! $stop->hasColumn('keeps_photos')) {
            $stop->addColumn('keeps_photos', 'boolean', ['default' => false]);
        }
        if ($schema->hasTable('pump_photo')) {
            return;
        }

        $photo = $schema->createTable('pump_photo');
        $photo->addColumn('id', 'uuid');
        $photo->addColumn('created_by_id', 'uuid');
        $photo->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $photo->addColumn('stop_id', 'uuid');
        $photo->addColumn('position', 'smallint');
        $photo->addColumn('type', 'string', ['length' => 32]);
        $photo->addColumn('created_on', 'datetime');
        $photo->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $photo->setPrimaryKey(['id']);
        $photo->addIndex(['created_by_id']);
        $photo->addIndex(['updated_by_id']);
        $photo->addIndex(['stop_id']);
        $photo->addForeignKeyConstraint('app_users', ['created_by_id'], ['id']);
        $photo->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id']);
        $photo->addForeignKeyConstraint('pump_stop', ['stop_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    /**
     * The files stay in data/pump-photos.
     */
    public function down(Schema $schema): void
    {
        $schema->dropTable('pump_photo');
        $schema->getTable('pump_stop')->dropColumn('keeps_photos');
    }
}
