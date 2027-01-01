<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Receipts: the photos and PDFs that are kept with a service. The table says
 * what there is; the files are in data/receipts.
 */
final class Version20270101000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added the receipts of a service.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('receipt')) {
            return;
        }

        $table = $schema->createTable('receipt');
        $table->addColumn('id', 'uuid');
        $table->addColumn('maintenance_id', 'uuid');
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('name', 'string', ['length' => 255]);
        $table->addColumn('type', 'string', ['length' => 32]);
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['maintenance_id'], 'IDX_5399B645F6C202BC');
        $table->addIndex(['created_by_id'], 'IDX_5399B645B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_5399B645896DBBDE');
        $table->addForeignKeyConstraint('maintenance', ['maintenance_id'], ['id'], [], 'FK_5399B645F6C202BC');
        $table->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_5399B645B03A8386');
        $table->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_5399B645896DBBDE');
    }

    /**
     * Removes the record of every receipt. The files stay in data/receipts.
     */
    public function down(Schema $schema): void
    {
        if ($schema->hasTable('receipt')) {
            $schema->dropTable('receipt');
        }
    }
}
