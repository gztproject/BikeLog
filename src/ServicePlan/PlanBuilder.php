<?php
namespace App\ServicePlan;

use App\Catalogue\CatalogueImporter;
use App\Catalogue\StandardCatalogue;
use App\Entity\Model\Model;
use App\Entity\ServicePlan\PlanLineCommand;
use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Fills a model's service plan from a starter template or from another
 * model's plan. Tasks the plan already has are left as they are.
 */
class PlanBuilder
{
    public function __construct(private EntityManagerInterface $entityManager, private StandardCatalogue $catalogue, private CatalogueImporter $importer)
    {
    }

    /**
     *
     * @param Model $model
     * @param string $templateKey
     * @param User $user
     * @return int number of lines added
     */
    public function applyTemplate(Model $model, string $templateKey, User $user): int
    {
        $templates = $this->catalogue->getTemplates();
        if (! array_key_exists($templateKey, $templates)) {
            throw new \InvalidArgumentException(sprintf('There is no plan template "%s".', $templateKey));
        }

        $lines = $templates[$templateKey]['lines'];
        $tasks = $this->importer->ensureTasks(array_keys($lines), $user);

        $added = 0;
        foreach ($lines as $taskCode => $line) {
            $task = $tasks[$taskCode];
            if ($model->getPlanLineFor($task) !== null) {
                continue;
            }

            $command = new PlanLineCommand();
            $command->task = $task;
            $command->distance = $line['distance'];
            $command->months = $line['months'];
            $command->notes = $line['notes'];
            $this->entityManager->persist($model->createPlanLine($command, $user));
            $added++;
        }

        $this->entityManager->flush();

        return $added;
    }

    /**
     *
     * @param Model $source
     * @param Model $target
     * @param User $user
     * @return int number of lines added
     */
    public function copyPlan(Model $source, Model $target, User $user): int
    {
        if ($source === $target) {
            return 0;
        }

        $added = 0;
        foreach ($source->getPlanLines() as $sourceLine) {
            if ($target->getPlanLineFor($sourceLine->getTask()) !== null) {
                continue;
            }

            $command = PlanLineCommand::fromPlanLine($sourceLine);
            $this->entityManager->persist($target->createPlanLine($command, $user));
            $added++;
        }

        $this->entityManager->flush();

        return $added;
    }
}
