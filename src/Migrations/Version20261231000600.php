<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Email reminders and overviews:
 *
 *   - a user chooses which emails to get and in which language; all are off
 *     until the user switches them on;
 *   - a sent notification records what a user was told about, so the daily run
 *     tells them once.
 */
final class Version20261231000600 extends AbstractMigration
{
    private const SETTINGS = ['email_reminders', 'email_monthly_overview', 'email_yearly_overview'];

    public function getDescription(): string
    {
        return 'Added the email settings of a user and the record of sent notifications.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('app_users')) {
            $users = $schema->getTable('app_users');
            foreach (self::SETTINGS as $column) {
                if (!$users->hasColumn($column)) {
                    $users->addColumn($column, 'boolean', ['default' => false]);
                }
            }
            if (!$users->hasColumn('locale')) {
                $users->addColumn('locale', 'string', ['length' => 5, 'notnull' => false]);
            }
        }

        if (!$schema->hasTable('sent_notification')) {
            $table = $schema->createTable('sent_notification');
            $table->addColumn('id', 'uuid');
            $table->addColumn('user_id', 'uuid');
            $table->addColumn('kind', 'string', ['length' => 16]);
            $table->addColumn('reference', 'string', ['length' => 191]);
            $table->addColumn('sent_on', 'datetime_immutable');
            $table->setPrimaryKey(['id']);
            $table->addIndex(['user_id'], 'IDX_B2C07F2A76ED395');
            $table->addUniqueIndex(['user_id', 'kind', 'reference'], 'UNIQ_SENT_NOTIFICATION');
            $table->addForeignKeyConstraint('app_users', ['user_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_B2C07F2A76ED395');
        }
    }

    /**
     * Removes the record of what was sent and every user's email settings.
     */
    public function down(Schema $schema): void
    {
        if ($schema->hasTable('sent_notification')) {
            $schema->dropTable('sent_notification');
        }

        if ($schema->hasTable('app_users')) {
            $users = $schema->getTable('app_users');
            foreach ([...self::SETTINGS, 'locale'] as $column) {
                if ($users->hasColumn($column)) {
                    $users->dropColumn($column);
                }
            }
        }
    }
}
