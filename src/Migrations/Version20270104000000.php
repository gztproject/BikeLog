<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Invitations by email that wait for an answer: from a workshop to a client,
 * or from an administrator to a new user.
 */
final class Version20270104000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added invitations by email.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('invitation')) {
            return;
        }

        $table = $schema->createTable('invitation');
        $table->addColumn('id', 'uuid');
        $table->addColumn('workshop_id', 'uuid', ['notnull' => false]);
        $table->addColumn('created_by_id', 'uuid');
        $table->addColumn('updated_by_id', 'uuid', ['notnull' => false]);
        $table->addColumn('email', 'string', ['length' => 255]);
        $table->addColumn('code_hash', 'string', ['length' => 64]);
        $table->addColumn('locale', 'string', ['length' => 5]);
        $table->addColumn('expires_on', 'datetime_immutable');
        $table->addColumn('created_on', 'datetime');
        $table->addColumn('updated_on', 'datetime', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['code_hash'], 'uniq_invitation_code');
        $table->addIndex(['workshop_id'], 'IDX_F11D61A21FDCE57C');
        $table->addIndex(['created_by_id'], 'IDX_F11D61A2B03A8386');
        $table->addIndex(['updated_by_id'], 'IDX_F11D61A2896DBBDE');
        $table->addForeignKeyConstraint('workshop', ['workshop_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_F11D61A21FDCE57C');
        $table->addForeignKeyConstraint('app_users', ['created_by_id'], ['id'], [], 'FK_F11D61A2B03A8386');
        $table->addForeignKeyConstraint('app_users', ['updated_by_id'], ['id'], [], 'FK_F11D61A2896DBBDE');
    }

    /**
     * Invitations that were not answered yet stop working. Accounts made through one stay.
     */
    public function down(Schema $schema): void
    {
        if ($schema->hasTable('invitation')) {
            $schema->dropTable('invitation');
        }
    }
}
