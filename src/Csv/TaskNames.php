<?php

namespace App\Csv;

use App\Entity\Task\Task;
use App\Repository\Task\TaskRepository;

/**
 * Tasks by what they are called, in any language. A name that two tasks share
 * in a language stands for neither.
 */
final class TaskNames
{
    /** @var array<string, Task|null>|null */
    private ?array $byName = null;

    public function __construct(private readonly TaskRepository $tasks)
    {
    }

    /**
     * The name to write, by which find() finds the task again.
     */
    public function of(Task $task, string $locale): string
    {
        $name = $task->getLocalizedName($locale);

        return $this->find($name) === $task ? $name : $task->getName();
    }

    public function find(string $name): ?Task
    {
        $this->byName ??= $this->read();

        return $this->byName[self::plain($name)] ?? null;
    }

    /**
     * @return array<string, Task|null>
     */
    private function read(): array
    {
        $named = [];
        $translated = [];
        foreach ($this->tasks->findAll() as $task) {
            $id = $task->getId()->toString();
            $named[self::plain($task->getName())][$id] = $task;
            foreach ($task->getTranslations() as $name) {
                $translated[self::plain((string) $name)][$id] = $task;
            }
        }

        // The name of a task itself goes before what another one is called in some language.
        return array_map(static fn (array $tasks): ?Task => count($tasks) === 1 ? reset($tasks) : null, $named + $translated);
    }

    private static function plain(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }
}
