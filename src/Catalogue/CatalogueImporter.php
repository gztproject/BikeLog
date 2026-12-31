<?php
namespace App\Catalogue;

use App\Entity\Component\Component;
use App\Entity\Component\CreateComponentCommand;
use App\Entity\Component\UpdateComponentCommand;
use App\Entity\Task\CreateTaskCommand;
use App\Entity\Task\Task;
use App\Entity\Task\UpdateTaskCommand;
use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Brings the standard catalogue into the database without disturbing what is
 * already there.
 *
 * An entry is "already there" when one has its code, or, failing that, its
 * name. Existing entries keep their names; they only receive the translations
 * they do not have yet, and the code if they were found by name. Nothing is
 * ever removed.
 */
class CatalogueImporter
{
    public function __construct(private EntityManagerInterface $entityManager, private StandardCatalogue $catalogue)
    {
    }

    /**
     * Adds every standard component and task that is missing.
     *
     * @param User $user
     * @return array ['components' => int added, 'tasks' => int added, 'translated' => int entries that received translations]
     */
    public function import(User $user): array
    {
        return $this->importTasks(array_keys($this->catalogue->getTasks()), $user, true);
    }

    /**
     * Makes sure the given standard tasks (and their components) exist and
     * returns them by code.
     *
     * @param string[] $taskCodes
     * @param User $user
     * @return Task[] code => Task
     */
    public function ensureTasks(array $taskCodes, User $user): array
    {
        return $this->importTasks($taskCodes, $user, false)['byCode'];
    }

    private function importTasks(array $taskCodes, User $user, bool $allComponents): array
    {
        $result = ['components' => 0, 'tasks' => 0, 'translated' => 0, 'byCode' => []];
        $standardComponents = $this->catalogue->getComponents();
        $standardTasks = $this->catalogue->getTasks();

        [$componentsByCode, $componentsByName] = $this->indexComponents();
        [$tasksByCode, $tasksByName] = $this->indexTasks();

        $wantedComponents = $allComponents ? array_keys($standardComponents) : [];
        foreach ($taskCodes as $taskCode) {
            if (! array_key_exists($taskCode, $standardTasks)) {
                throw new \InvalidArgumentException(sprintf('"%s" is not a task of the standard catalogue.', $taskCode));
            }
            if ($standardTasks[$taskCode]['component'] !== null) {
                $wantedComponents[] = $standardTasks[$taskCode]['component'];
            }
        }

        $components = [];
        foreach (array_unique($wantedComponents) as $code) {
            $standard = $standardComponents[$code];
            $component = $componentsByCode[$code] ?? $componentsByName[self::key($standard['name'])] ?? null;

            if ($component === null) {
                $command = new CreateComponentCommand();
                $command->code = $code;
                $command->name = $standard['name'];
                $command->translations = $standard['translations'];
                $component = $user->createComponent($command);
                $this->entityManager->persist($component);
                $componentsByName[self::key($standard['name'])] = $component;
                $result['components']++;
            } else {
                if (! isset($componentsByCode[$code])) {
                    // Found by its name: from now on it is found by the code.
                    $component->adoptCode($code);
                }
                if (($missing = array_diff_key($standard['translations'], $component->getTranslations())) !== []) {
                    $command = UpdateComponentCommand::fromComponent($component);
                    $command->translations = $command->translations + $missing;
                    $component->update($command, $user);
                    $result['translated']++;
                }
            }

            $components[$code] = $component;
        }

        foreach ($taskCodes as $code) {
            $standard = $standardTasks[$code];
            $task = $tasksByCode[$code] ?? $tasksByName[self::key($standard['name'])] ?? null;

            if ($task === null) {
                $command = new CreateTaskCommand();
                $command->code = $code;
                $command->component = $standard['component'] === null ? null : $components[$standard['component']];
                $command->name = $standard['name'];
                $command->translations = $standard['translations'];
                $task = $user->createTask($command);
                $this->entityManager->persist($task);
                $tasksByName[self::key($standard['name'])] = $task;
                $result['tasks']++;
            } else {
                if (! isset($tasksByCode[$code])) {
                    $task->adoptCode($code);
                }
                if (($missing = array_diff_key($standard['translations'], $task->getTranslations())) !== []) {
                    $command = UpdateTaskCommand::fromTask($task);
                    $command->translations = $command->translations + $missing;
                    $task->update($command, $user);
                    $result['translated']++;
                }
            }

            $result['byCode'][$code] = $task;
        }

        $this->entityManager->flush();

        return $result;
    }

    private function indexComponents(): array
    {
        $byCode = [];
        $byName = [];
        foreach ($this->entityManager->getRepository(Component::class)->findAll() as $component) {
            if ($component->getCode() !== null) {
                $byCode[$component->getCode()] = $component;
            }
            $byName[self::key($component->getName())] ??= $component;
        }

        return [$byCode, $byName];
    }

    private function indexTasks(): array
    {
        $byCode = [];
        $byName = [];
        foreach ($this->entityManager->getRepository(Task::class)->findAll() as $task) {
            if ($task->getCode() !== null) {
                $byCode[$task->getCode()] = $task;
            }
            $byName[self::key($task->getName())] ??= $task;
        }

        return [$byCode, $byName];
    }

    private static function key(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }
}
