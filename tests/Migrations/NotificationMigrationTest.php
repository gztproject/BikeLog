<?php

namespace App\Tests\Migrations;

/**
 * The migration that adds the email settings of a user and the record of what
 * was sent.
 */
class NotificationMigrationTest extends MigrationTestCase
{
    private const MIGRATION = 'DoctrineMigrations\\Version20261231000600';

    private const BEFORE = 'DoctrineMigrations\\Version20261231000500';

    private const SETTINGS = ['email_reminders', 'email_monthly_overview', 'email_yearly_overview', 'locale'];

    public function testAnInstallFromBeforeEndsUpAsTheMappingsDescribeIt(): void
    {
        // What the mappings ask for, to compare with.
        $this->createTablesFromMappings();
        $expected = $this->schema();
        $this->startOver();

        // An install as the release before left it.
        $result = $this->console(['command' => 'doctrine:migrations:migrate', 'version' => self::BEFORE, '--no-interaction' => true]);
        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        self::assertNotContains('sent_notification', $this->applicationTables());
        $users = $this->schema()->getTable('app_users');
        foreach (self::SETTINGS as $column) {
            self::assertFalse($users->hasColumn($column));
        }

        $result = $this->console(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        // The two tables this migration touches. The older ones are compared
        // on real database servers: SQLite rebuilds a table to alter it.
        $actual = $this->schema();
        $comparator = $this->connection()->createSchemaManager()->createComparator();
        foreach (['app_users', 'sent_notification'] as $table) {
            self::assertTrue($actual->hasTable($table), $table.' is missing.');
            $diff = $comparator->compareTables($expected->getTable($table), $actual->getTable($table));
            self::assertTrue($diff->isEmpty(), $table.' differs from its mapping.');
        }
    }

    public function testExistingUsersGetEveryEmailSwitchedOff(): void
    {
        $result = $this->console(['command' => 'doctrine:migrations:migrate', 'version' => self::BEFORE, '--no-interaction' => true]);
        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        $id = '11111111-1111-6111-8111-111111111111';
        $this->connection()->insert('app_users', [
            'id' => $id,
            'created_by_id' => $id,
            'username' => 'from-before',
            'first_name' => 'From',
            'last_name' => 'Before',
            'password' => 'x',
            'roles' => 'a:1:{i:0;s:9:"ROLE_USER";}',
            'email' => 'before@example.test',
            'is_active' => 1,
            'profile_picture_filename' => '',
            'created_on' => '2026-01-01 00:00:00',
        ]);

        $result = $this->console(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        $row = $this->connection()->fetchAssociative('SELECT email_reminders, email_monthly_overview, email_yearly_overview, locale FROM app_users WHERE id = ?', [$id]);
        self::assertSame([0, 0, 0, null], [(int) $row['email_reminders'], (int) $row['email_monthly_overview'], (int) $row['email_yearly_overview'], $row['locale']]);
    }

    public function testAnInstallThatAlreadyHasItIsLeftAsItIs(): void
    {
        $this->createTablesFromMappings();
        $before = $this->schema();

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--up' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        $this->assertSameTables($before, $this->schema());
    }

    public function testUndoingItRemovesTheRecordAndTheSettingsAndNothingElse(): void
    {
        $this->createTablesFromMappings();
        $before = $this->applicationTables();
        $columnsBefore = array_keys($this->schema()->getTable('app_users')->getColumns());

        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--down' => true]);

        self::assertSame(0, $result->getStatusCode(), $this->printed($result));
        self::assertSame(['sent_notification'], array_values(array_diff($before, $this->applicationTables())));
        $removed = array_values(array_diff($columnsBefore, array_keys($this->schema()->getTable('app_users')->getColumns())));
        sort($removed);
        $expected = self::SETTINGS;
        sort($expected);
        self::assertSame($expected, $removed);
    }
}
