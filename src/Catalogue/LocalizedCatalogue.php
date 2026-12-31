<?php
namespace App\Catalogue;

use App\Entity\Component\Component;
use App\Entity\Task\Task;
use App\Repository\Component\ComponentRepository;
use App\Repository\Task\TaskRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Components and tasks in the reader's language: their names, and lists
 * sorted by those names.
 */
class LocalizedCatalogue
{
    private ?array $sortedTasks = null;

    public function __construct(private TaskRepository $tasks, private ComponentRepository $components, private TranslatorInterface $translator)
    {
    }

    public function getLocale(): string
    {
        return $this->translator->getLocale();
    }

    /**
     * The name of a component or task in the reader's language.
     *
     * @param Component|Task|null $entry
     * @return string
     */
    public function name($entry): string
    {
        if ($entry === null) {
            return '';
        }

        return $entry->getLocalizedName($this->getLocale());
    }

    /**
     * The heading a task is listed under: its component, or "General".
     *
     * @param Task $task
     * @return string
     */
    public function groupName(Task $task): string
    {
        return $task->getComponent() === null
            ? $this->translator->trans('label.generalTasks')
            : $this->name($task->getComponent());
    }

    /**
     * Every task, sorted by component and then by name, general tasks last.
     *
     * @return Task[]
     */
    public function getSortedTasks(): array
    {
        if ($this->sortedTasks !== null) {
            return $this->sortedTasks;
        }

        $tasks = $this->tasks->findAllWithComponents();
        usort($tasks, [$this, 'compareTasks']);

        return $this->sortedTasks = $tasks;
    }

    /**
     *
     * @return Component[]
     */
    public function getSortedComponents(): array
    {
        $components = $this->components->findAll();
        usort($components, fn (Component $left, Component $right): int => $this->compareNames($this->name($left), $this->name($right)));

        return $components;
    }

    /**
     * Sorts tasks by component and then by name, general tasks last.
     *
     * @param Task $left
     * @param Task $right
     * @return int
     */
    public function compareTasks(Task $left, Task $right): int
    {
        $leftGeneral = $left->getComponent() === null;
        $rightGeneral = $right->getComponent() === null;
        if ($leftGeneral !== $rightGeneral) {
            return $leftGeneral <=> $rightGeneral;
        }

        return $this->compareNames($this->name($left->getComponent()), $this->name($right->getComponent()))
            ?: $this->compareNames($this->name($left), $this->name($right));
    }

    private function compareNames(string $left, string $right): int
    {
        $collator = class_exists(\Collator::class) ? new \Collator($this->getLocale()) : null;

        return $collator !== null ? (int) $collator->compare($left, $right) : strcasecmp($left, $right);
    }
}
