<?php

namespace App\Tests\Migrations;

/**
 * Jobs that were recorded as "Miscellaneous" are called by the note beside
 * them from then on. Nothing else changes, and no job or cost is lost.
 */
class OwnWordsMigrationTest extends MigrationTestCase
{
    private const MIGRATION = 'DoctrineMigrations\\Version20270103000000';

    private int $rows = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTablesFromMappings();
    }

    public function testJobsWithANoteAreCalledByItAndTheTaskGoes(): void
    {
        $misc = $this->task(' miscellaneous ');
        $oil = $this->task('Replace engine oil');
        $welded = $this->job($misc, 'Zavarjen izpuh', '25.00');
        $noted = $this->job($oil, '10W40', '40.00');

        self::assertStringContainsString('1 of 1 jobs are called by their note now.', $this->migrate());

        self::assertSame(['Replace engine oil'], $this->tasks());
        self::assertSame([null, 'Zavarjen izpuh', 25.0], $this->read($welded));
        self::assertSame([$oil, '10W40', 40.0], $this->read($noted), 'a note about a real task stays a note');
    }

    public function testAJobWithoutANoteKeepsTheTask(): void
    {
        $misc = $this->task('Razno');
        $described = $this->job($misc, 'Stikalo za neutral', '25.00');
        $empty = $this->job($misc, ' ', '5.00');
        $missing = $this->job($misc, null, '7.00');

        self::assertStringContainsString('1 of 3 jobs', $this->migrate());

        self::assertSame(['Razno'], $this->tasks());
        self::assertNull($this->read($described)[0]);
        self::assertSame($misc, $this->read($empty)[0]);
        self::assertSame($misc, $this->read($missing)[0]);
    }

    public function testATaskInAPlanOrOfTheStandardCatalogueIsLeftAlone(): void
    {
        $followed = $this->task('Misc');
        $this->connection()->insert('plan_line', ['id' => $this->id(), 'created_by_id' => $this->id(), 'task_id' => $followed, 'distance' => 1000, 'enabled' => 1, 'created_on' => '2026-01-01 10:00:00']);
        $standard = $this->task('Other', 'other_work');
        $jobs = [$this->job($followed, 'Chain guard', '1.00'), $this->job($standard, 'Mirror', '2.00')];

        self::assertStringContainsString('"Misc" is part of a service plan and stays a task.', $this->migrate());

        self::assertSame(['Misc', 'Other'], $this->tasks());
        self::assertSame([$followed, $standard], [$this->read($jobs[0])[0], $this->read($jobs[1])[0]]);
    }

    private function migrate(): string
    {
        $result = $this->console(['command' => 'doctrine:migrations:execute', 'versions' => [self::MIGRATION], '--up' => true]);
        self::assertSame(0, $result->getStatusCode(), $this->printed($result));

        return $this->printed($result);
    }

    private function task(string $name, ?string $code = null): string
    {
        $id = $this->id();
        $this->connection()->insert('task', ['id' => $id, 'created_by_id' => $this->id(), 'name' => $name, 'code' => $code, 'created_on' => '2026-01-01 10:00:00']);

        return $id;
    }

    private function job(string $task, ?string $note, string $cost): string
    {
        $id = $this->id();
        $this->connection()->insert('maintenance_task', ['id' => $id, 'created_by_id' => $this->id(), 'task_id' => $task, 'comment' => $note, 'cost' => $cost, 'created_on' => '2026-01-01 10:00:00']);

        return $id;
    }

    /**
     * @return array{?string, ?string, float}
     */
    private function read(string $job): array
    {
        $row = $this->connection()->fetchAssociative('SELECT task_id, comment, cost FROM maintenance_task WHERE id = ?', [$job]);

        return [$row['task_id'], $row['comment'], (float) $row['cost']];
    }

    /**
     * @return list<string>
     */
    private function tasks(): array
    {
        return array_map('trim', $this->connection()->fetchFirstColumn('SELECT name FROM task ORDER BY name'));
    }

    private function id(): string
    {
        return sprintf('00000000-0000-6000-8000-%012d', ++$this->rows);
    }
}
