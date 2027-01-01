<?php
namespace App\Controller\ServicePlan;

use App\Catalogue\LocalizedCatalogue;
use App\Catalogue\StandardCatalogue;
use App\Due\DueList;
use App\Entity\Bike\Bike;
use App\Entity\Manufacturer\CreateManufacturerCommand;
use App\Entity\Manufacturer\Manufacturer;
use App\Entity\Model\CreateModelCommand;
use App\Entity\Model\Model;
use App\Entity\ServicePlan\PlanLine;
use App\Entity\ServicePlan\PlanLineCommand;
use App\Entity\Task\Task;
use App\Form\Model\NewModelData;
use App\Form\Model\NewModelType;
use App\Log\TaskHistory;
use App\Repository\Manufacturer\ManufacturerRepository;
use App\Repository\Model\ModelRepository;
use App\Repository\Task\TaskRepository;
use App\ServicePlan\PlanBuilder;
use App\ServicePlan\PlanLineInput;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The service plan of a model (administrators) and of one vehicle (its owner).
 */
class ServicePlanController extends AbstractController
{
    private const UUID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

    private const BIKE = '/dashboard/bike/{id<' . self::UUID . '>}';

    private const MODEL = '/admin/model/{id<' . self::UUID . '>}';

    /** One token for every form on the plan pages. */
    private const TOKEN = 'service_plan';

    public function __construct(private EntityManagerInterface $entityManager, private LocalizedCatalogue $catalogue, private StandardCatalogue $standardCatalogue)
    {
    }

    /*
     * ===============================
     * A vehicle's plan
     * ===============================
     */
    #[Route(self::BIKE . '/service-plan', methods: ['GET'], name: 'bike_service_plan')]
    public function bike(Bike $bike, ModelRepository $models, DueList $due): Response
    {
        $this->denyUnlessOwner($bike);

        $entries = [];
        foreach ($bike->getServicePlan() as $entry) {
            $entries[$entry['task']->getId()->toString()] = $entry + ['status' => null];
        }

        // What is followed goes first, in the same order as on the other pages; then what has no interval, then what is switched off.
        $followed = [];
        foreach ($due->forBike($bike) as $item) {
            if ($item->isService()) {
                $taskId = $item->task->getId()->toString();
                $followed[$taskId] = ['status' => $item->serviceStatus] + $entries[$taskId];
            }
        }
        $rest = array_diff_key($entries, $followed);
        // What was done without being in the plan can be added to it, as often as it was needed so far.
        $doneBefore = array_diff_key(TaskHistory::allOf($bike), $entries);

        return $this->render('dashboard/bike/plan.html.twig', [
            'bike' => $bike,
            'followed' => $followed,
            'withoutInterval' => array_filter($rest, static fn (array $entry): bool => $entry['enabled']),
            'switchedOff' => array_filter($rest, static fn (array $entry): bool => ! $entry['enabled']),
            'doneBefore' => $doneBefore,
            'availableTaskGroups' => $this->getAvailableTaskGroups(array_fill_keys(array_keys($entries), true)),
            'availableModels' => $this->getSortedModels($models),
            'kinds' => Bike::KINDS,
            'token' => self::TOKEN,
        ]);
    }

    /**
     * Changes how one task of the plan applies to this vehicle: its own
     * interval, switched off, or back to what the model says.
     */
    #[Route(self::BIKE . '/service-plan/task/{task<' . self::UUID . '>}', methods: ['POST'], name: 'bike_plan_task')]
    public function bikeTask(Request $request, Bike $bike, #[MapEntity(id: 'task')] Task $task): Response
    {
        $this->denyUnlessOwner($bike);
        $this->checkToken($request);

        $ownLine = $bike->getOwnPlanLineFor($task);
        $modelLine = $bike->getModel()?->getPlanLineFor($task);
        $action = (string) $request->request->get('action', 'save');

        if ($action === 'reset' || ($action === 'disable' && $modelLine === null)) {
            // Without a line of its own the vehicle follows the model again;
            // a task only this vehicle had simply leaves its plan.
            if ($ownLine !== null) {
                $bike->removePlanLine($ownLine);
                $this->entityManager->remove($ownLine);
                $this->entityManager->flush();
                $this->addFlash('success', $modelLine !== null ? 'flash.servicePlan.bikeLineReset' : 'flash.servicePlan.lineRemoved');
            }
        } elseif ($action === 'disable') {
            $command = new PlanLineCommand();
            $command->task = $task;
            $command->enabled = false;
            $this->saveBikeLine($bike, $ownLine, $command);
            $this->addFlash('success', 'flash.servicePlan.taskSwitchedOff');
        } else {
            $this->saveBikeLineFromRequest($request, $bike, $task);
        }

        return $this->redirectToRoute('bike_service_plan', ['id' => $bike->getId()]);
    }

    /**
     * Adds a task the model's plan does not have to this vehicle's plan.
     */
    #[Route(self::BIKE . '/service-plan/line', methods: ['POST'], name: 'bike_plan_line_add')]
    public function bikeAddLine(Request $request, Bike $bike, TaskRepository $tasks): Response
    {
        $this->denyUnlessOwner($bike);
        $this->checkToken($request);

        $task = $this->findTask($request, $tasks);
        if ($task === null) {
            $this->addFlash('warning', 'flash.servicePlan.taskRequired');
        } else {
            $this->saveBikeLineFromRequest($request, $bike, $task);
        }

        return $this->redirectToRoute('bike_service_plan', ['id' => $bike->getId()]);
    }

    /**
     * Says what kind of vehicle this is and which model's plan it follows.
     */
    #[Route(self::BIKE . '/vehicle', methods: ['POST'], name: 'bike_vehicle')]
    public function vehicle(Request $request, Bike $bike, ModelRepository $models): Response
    {
        $this->denyUnlessOwner($bike);
        $this->checkToken($request);

        $kind = (string) $request->request->get('kind');
        $modelId = trim((string) $request->request->get('model'));
        $model = null;

        if ($modelId !== '') {
            $model = preg_match('/^' . self::UUID . '$/', $modelId) ? $models->find($modelId) : null;
            if ($model === null) {
                $this->addFlash('warning', 'flash.servicePlan.modelUnknown');

                return $this->redirectToRoute('bike_service_plan', ['id' => $bike->getId()]);
            }
        }

        if (! in_array($kind, Bike::KINDS, true)) {
            $this->addFlash('warning', 'flash.servicePlan.kindUnknown');
        } else {
            $bike->changeVehicle($kind, $model, $this->getUser());
            $this->entityManager->flush();
            $this->addFlash('success', 'flash.servicePlan.vehicleSaved');
        }

        return $this->redirectToRoute('bike_service_plan', ['id' => $bike->getId()]);
    }

    /*
     * ===============================
     * A model's plan
     * ===============================
     */
    /**
     * The makes and models that users choose from for their vehicles.
     */
    #[Route('/admin/models', methods: ['GET'], name: 'admin_models')]
    public function models(ModelRepository $models): Response
    {
        $vehicles = $models->countVehicles();
        $makes = [];
        foreach ($this->getSortedModels($models) as $model) {
            $manufacturer = $model->getManufacturer();
            $make = $manufacturer->getId()->toString();
            $makes[$make] ??= ['name' => $manufacturer->getName(), 'models' => []];
            $makes[$make]['models'][] = ['model' => $model, 'vehicles' => $vehicles[$model->getId()->toString()] ?? 0];
        }

        return $this->render('admin/servicePlan/models.html.twig', ['makes' => array_values($makes)]);
    }

    #[Route('/admin/service-plans', methods: ['GET'], name: 'admin_service_plans')]
    public function plans(ModelRepository $models): Response
    {
        $sorted = $this->getSortedModels($models);
        if (empty($sorted)) {
            return $this->redirectToRoute('admin_model_new');
        }

        return $this->redirectToRoute('admin_model_service_plan', ['id' => $sorted[0]->getId()]);
    }

    #[Route('/admin/model/new', methods: ['GET', 'POST'], name: 'admin_model_new')]
    public function newModel(Request $request, ModelRepository $models, ManufacturerRepository $manufacturers, PlanBuilder $planBuilder): Response
    {
        $data = new NewModelData();
        $form = $this->createForm(NewModelType::class, $data, [
            'plan_sources' => $this->getPlanSourceChoices($models, null),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $manufacturer = $data->manufacturer ?? $this->findOrCreateManufacturer(trim((string) $data->manufacturerName), $manufacturers);

            $command = new CreateModelCommand();
            $command->name = trim((string) $data->name);
            $command->alterName = trim((string) $data->alterName);
            $command->displacement = (int) $data->displacement;
            $command->yearFrom = (int) $data->yearFrom;
            $command->yearTo = (int) ($data->yearTo ?? $data->yearFrom);
            $command->fuelTankSize = (float) $data->fuelTankSize;
            $command->vinRanges = [];

            $model = $manufacturer->createModel($command, $this->getUser());
            $this->entityManager->persist($model);
            $this->entityManager->flush();

            $added = $this->fillPlan($model, (string) $data->planSource, $models, $planBuilder);
            $this->addFlash('success', 'flash.servicePlan.modelCreated');
            if ($added > 0) {
                $this->addFlash('info', 'flash.servicePlan.checkIntervals');
            }

            return $this->redirectToRoute('admin_model_service_plan', ['id' => $model->getId()]);
        }

        return $this->render('admin/servicePlan/new_model.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route(self::MODEL . '/service-plan', methods: ['GET'], name: 'admin_model_service_plan')]
    public function model(Model $model, ModelRepository $models, ManufacturerRepository $manufacturers): Response
    {
        $entries = [];
        $plannedTaskIds = [];
        foreach ($model->getPlanLines() as $line) {
            $plannedTaskIds[$line->getTask()->getId()->toString()] = true;
            $entries[] = ['task' => $line->getTask(), 'line' => $line];
        }

        $sortedManufacturers = $manufacturers->findAll();
        usort($sortedManufacturers, static fn (Manufacturer $left, Manufacturer $right): int => strcasecmp($left->getName(), $right->getName()));

        return $this->render('admin/servicePlan/model.html.twig', [
            'model' => $model,
            'availableManufacturers' => array_values(array_filter($sortedManufacturers, static fn (Manufacturer $manufacturer): bool => ! $manufacturer->getModels()->isEmpty())),
            'availableModels' => $this->getSortedModels($models),
            'servicePlanGroups' => $this->groupByComponent($entries),
            'availableTaskGroups' => $this->getAvailableTaskGroups($plannedTaskIds),
            'planSources' => $this->getPlanSourceChoices($models, $model),
            'token' => self::TOKEN,
        ]);
    }

    #[Route(self::MODEL . '/service-plan/line', methods: ['POST'], name: 'admin_model_plan_line_add')]
    public function modelAddLine(Request $request, Model $model, TaskRepository $tasks): Response
    {
        $this->checkToken($request);

        $task = $this->findTask($request, $tasks);
        if ($task === null) {
            $this->addFlash('warning', 'flash.servicePlan.taskRequired');
        } elseif ($model->getPlanLineFor($task) !== null) {
            $this->addFlash('warning', 'flash.servicePlan.modelTaskExists');
        } else {
            [$command, $error] = PlanLineInput::read($request->request, $task);
            if ($command === null) {
                $this->addFlash('warning', $error);
            } else {
                $this->entityManager->persist($model->createPlanLine($command, $this->getUser()));
                $this->entityManager->flush();
                $this->addFlash('success', 'flash.servicePlan.lineAdded');
            }
        }

        return $this->redirectToRoute('admin_model_service_plan', ['id' => $model->getId()]);
    }

    #[Route(self::MODEL . '/service-plan/line/{line<' . self::UUID . '>}', methods: ['POST'], name: 'admin_model_plan_line_update')]
    public function modelUpdateLine(Request $request, Model $model, #[MapEntity(id: 'line')] PlanLine $line): Response
    {
        $this->checkToken($request);
        $this->denyUnlessLineOf($model, $line);

        [$command, $error] = PlanLineInput::read($request->request, $line->getTask());
        if ($command === null) {
            $this->addFlash('warning', $error);
        } else {
            $line->update($command, $this->getUser());
            $this->entityManager->flush();
            $this->addFlash('success', 'flash.servicePlan.lineSaved');
        }

        return $this->redirectToRoute('admin_model_service_plan', ['id' => $model->getId()]);
    }

    #[Route(self::MODEL . '/service-plan/line/{line<' . self::UUID . '>}/delete', methods: ['POST'], name: 'admin_model_plan_line_delete')]
    public function modelDeleteLine(Request $request, Model $model, #[MapEntity(id: 'line')] PlanLine $line): Response
    {
        $this->checkToken($request);
        $this->denyUnlessLineOf($model, $line);

        $model->removePlanLine($line);
        $this->entityManager->remove($line);
        $this->entityManager->flush();
        $this->addFlash('success', 'flash.servicePlan.lineRemoved');

        return $this->redirectToRoute('admin_model_service_plan', ['id' => $model->getId()]);
    }

    /**
     * Adds the lines of a starter template or of another model's plan that
     * this plan does not have yet.
     */
    #[Route(self::MODEL . '/service-plan/fill', methods: ['POST'], name: 'admin_model_plan_fill')]
    public function modelFill(Request $request, Model $model, ModelRepository $models, PlanBuilder $planBuilder): Response
    {
        $this->checkToken($request);

        $added = $this->fillPlan($model, (string) $request->request->get('source'), $models, $planBuilder);
        if ($added === null) {
            $this->addFlash('warning', 'flash.servicePlan.sourceUnknown');
        } elseif ($added === 0) {
            $this->addFlash('info', 'flash.servicePlan.nothingToAdd');
        } else {
            $this->addFlash('success', 'flash.servicePlan.linesAdded');
            $this->addFlash('info', 'flash.servicePlan.checkIntervals');
        }

        return $this->redirectToRoute('admin_model_service_plan', ['id' => $model->getId()]);
    }

    /*
     * ===============================
     * Helpers
     * ===============================
     */
    private function denyUnlessOwner(Bike $bike): void
    {
        if ($bike->getOwner() != $this->getUser()) {
            throw $this->createAccessDeniedException("Bikes can only be shown to their owners.");
        }
    }

    private function denyUnlessLineOf(Model $model, PlanLine $line): void
    {
        if ($line->getModel() !== $model) {
            throw $this->createNotFoundException("That line is not part of this model's plan.");
        }
    }

    private function checkToken(Request $request): void
    {
        if (! $this->isCsrfTokenValid(self::TOKEN, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    private function findTask(Request $request, TaskRepository $tasks): ?Task
    {
        $taskId = trim((string) $request->request->get('task'));

        return preg_match('/^' . self::UUID . '$/', $taskId) ? $tasks->find($taskId) : null;
    }

    private function saveBikeLineFromRequest(Request $request, Bike $bike, Task $task): void
    {
        [$command, $error] = PlanLineInput::read($request->request, $task);
        if ($command === null) {
            $this->addFlash('warning', $error);

            return;
        }

        $this->saveBikeLine($bike, $bike->getOwnPlanLineFor($task), $command);
        $this->addFlash('success', 'flash.servicePlan.bikeLineSaved');
    }

    private function saveBikeLine(Bike $bike, ?PlanLine $ownLine, PlanLineCommand $command): void
    {
        if ($ownLine !== null) {
            $ownLine->update($command, $this->getUser());
        } else {
            $this->entityManager->persist($bike->createPlanLine($command, $this->getUser()));
        }

        $this->entityManager->flush();
    }

    /**
     *
     * @return int|null lines added, or null when the source is not a known template or model
     */
    private function fillPlan(Model $model, string $source, ModelRepository $models, PlanBuilder $planBuilder): ?int
    {
        if ($source === '') {
            return 0;
        }

        [$kind, $key] = array_pad(explode(':', $source, 2), 2, '');

        if ($kind === 'template' && $this->standardCatalogue->hasTemplate($key)) {
            return $planBuilder->applyTemplate($model, $key, $this->getUser());
        }

        if ($kind === 'model' && preg_match('/^' . self::UUID . '$/', $key) && ($sourceModel = $models->find($key)) !== null) {
            return $planBuilder->copyPlan($sourceModel, $model, $this->getUser());
        }

        return null;
    }

    private function findOrCreateManufacturer(string $name, ManufacturerRepository $manufacturers): Manufacturer
    {
        foreach ($manufacturers->findAll() as $manufacturer) {
            if (mb_strtolower($manufacturer->getName()) === mb_strtolower($name)) {
                return $manufacturer;
            }
        }

        $command = new CreateManufacturerCommand();
        $command->name = $name;
        $manufacturer = $this->getUser()->createManufacturer($command);
        $this->entityManager->persist($manufacturer);

        return $manufacturer;
    }

    /**
     * Where a plan can be filled from: the starter templates and every other
     * model that has a plan.
     *
     * @return array group label => [label => value]
     */
    private function getPlanSourceChoices(ModelRepository $models, ?Model $except): array
    {
        $templates = [];
        foreach ($this->standardCatalogue->getTemplates() as $key => $template) {
            $label = $template['translations'][$this->catalogue->getLocale()] ?? $template['name'];
            $templates[$label] = 'template:' . $key;
        }

        $copies = [];
        foreach ($this->getSortedModels($models) as $model) {
            if ($model === $except || $model->getPlanLines()->isEmpty()) {
                continue;
            }
            $copies[trim((string) $model . ' ' . $model->getAlterName())] = 'model:' . $model->getId()->toString();
        }

        $choices = [];
        if (! empty($templates)) {
            $choices['label.planSourceTemplates'] = $templates;
        }
        if (! empty($copies)) {
            $choices['label.planSourceModels'] = $copies;
        }

        return $choices;
    }

    /**
     *
     * @return Model[]
     */
    private function getSortedModels(ModelRepository $models): array
    {
        $sorted = $models->findAll();
        usort($sorted, static function (Model $left, Model $right): int {
            return strcasecmp($left->getManufacturer()->getName(), $right->getManufacturer()->getName())
                ?: strcasecmp($left->getName(), $right->getName())
                ?: strcasecmp($left->getAlterName(), $right->getAlterName());
        });

        return $sorted;
    }

    /**
     * The catalogue tasks a plan does not use yet, grouped by component.
     *
     * @param bool[] $plannedTaskIds task id => true
     * @return array
     */
    private function getAvailableTaskGroups(array $plannedTaskIds): array
    {
        $entries = [];
        foreach ($this->catalogue->getSortedTasks() as $task) {
            if (! isset($plannedTaskIds[$task->getId()->toString()])) {
                $entries[] = ['task' => $task];
            }
        }

        return $this->groupByComponent($entries);
    }

    /**
     * Groups entries (each with a 'task') by the task's component, in the
     * reader's language, general tasks last.
     *
     * @param array[] $entries
     * @return array[] each with 'component', 'name' and 'entries'
     */
    private function groupByComponent(array $entries): array
    {
        usort($entries, fn (array $left, array $right): int => $this->catalogue->compareTasks($left['task'], $right['task']));

        $groups = [];
        foreach ($entries as $entry) {
            $component = $entry['task']->getComponent();
            $key = $component?->getId()->toString() ?? '';
            $groups[$key] ??= [
                'component' => $component,
                'name' => $this->catalogue->groupName($entry['task']),
                'entries' => [],
            ];
            $groups[$key]['entries'][] = $entry;
        }

        return array_values($groups);
    }
}
