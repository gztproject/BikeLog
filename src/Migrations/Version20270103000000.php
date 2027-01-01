<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Jobs in words of their own. A service could only list tasks of the catalogue
 * before, so installs made a task called "Miscellaneous" and wrote what was
 * really done into the note beside it. Those jobs are called by their note now.
 *
 * The columns are there already. Only rows are changed here, so on a failure
 * the database rolls back to how it was.
 */
final class Version20270103000000 extends AbstractMigration
{
    /** What such a task is called, in lower case. */
    private const NAMES = ['miscellaneous', 'misc', 'misc.', 'other', 'razno', 'ostalo', 'drugo'];

    public function getDescription(): string
    {
        return 'Turned the jobs recorded as "Miscellaneous" into jobs in words of their own.';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->connection->fetchAllAssociative('SELECT id, name FROM task WHERE code IS NULL') as $task) {
            if (!in_array(mb_strtolower(trim((string) $task['name'])), self::NAMES, true)) {
                continue;
            }

            // In a plan it is followed by when it was last done, so there it has to stay what it is.
            if ((int) $this->connection->fetchOne('SELECT COUNT(*) FROM plan_line WHERE task_id = ?', [$task['id']]) > 0) {
                $this->write(sprintf('"%s" is part of a service plan and stays a task.', $task['name']));
                continue;
            }

            $jobs = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM maintenance_task WHERE task_id = ?', [$task['id']]);
            $described = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM maintenance_task WHERE task_id = ? AND TRIM(comment) <> ''", [$task['id']]);

            if ($described > 0) {
                $this->addSql("UPDATE maintenance_task SET task_id = NULL WHERE task_id = ? AND TRIM(comment) <> ''", [$task['id']]);
            }

            // Without a note there is nothing else to call a job by, and the task is kept for those.
            if ($described === $jobs) {
                $this->addSql('DELETE FROM task WHERE id = ?', [$task['id']]);
            }

            $this->write(sprintf('"%s": %d of %d jobs are called by their note now.', $task['name'], $described, $jobs));
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'Nothing says any more which jobs were recorded as "Miscellaneous". Restore the database from the backup taken before the update.'
        );
    }
}
