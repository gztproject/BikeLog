<?php
namespace App\Controller\Catalogue;

use App\Catalogue\CatalogueImporter;
use App\Catalogue\LocalizedCatalogue;
use App\Entity\Component\Component;
use App\Entity\Component\CreateComponentCommand;
use App\Entity\Component\UpdateComponentCommand;
use App\Entity\Task\CreateTaskCommand;
use App\Entity\Task\Task;
use App\Entity\Task\UpdateTaskCommand;
use App\Form\Catalogue\ComponentType;
use App\Form\Catalogue\TaskType;
use App\Repository\Component\ComponentRepository;
use App\Repository\ServicePlan\PlanLineRepository;
use App\Repository\Task\TaskRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The shared catalogue: the components that get serviced and the tasks done
 * on them. Service plans and maintenance entries all point at these.
 */
#[Route('/admin/catalogue')]
class CatalogueController extends AbstractController
{
    private const UUID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

    private const TOKEN = 'catalogue';

    public function __construct(private EntityManagerInterface $entityManager, private LocalizedCatalogue $catalogue, private TranslatorInterface $translator)
    {
    }

    #[Route('', methods: ['GET'], name: 'admin_catalogue')]
    public function index(TaskRepository $tasks, PlanLineRepository $planLines): Response
    {
        $planUse = $planLines->countByTask();
        $historyUse = $tasks->countMaintenanceUseByTask();

        $groups = [];
        foreach ($this->catalogue->getSortedComponents() as $component) {
            $groups[$component->getId()->toString()] = ['component' => $component, 'tasks' => []];
        }
        $general = [];

        foreach ($this->catalogue->getSortedTasks() as $task) {
            $taskId = $task->getId()->toString();
            $row = [
                'task' => $task,
                'planUse' => $planUse[$taskId] ?? 0,
                'historyUse' => $historyUse[$taskId] ?? 0,
            ];

            if ($task->getComponent() === null) {
                $general[] = $row;
            } else {
                $groups[$task->getComponent()->getId()->toString()]['tasks'][] = $row;
            }
        }

        return $this->render('admin/catalogue/index.html.twig', [
            'groups' => array_values($groups),
            'generalTasks' => $general,
            'token' => self::TOKEN,
        ]);
    }

    /**
     * Adds the standard components and tasks that this install does not have.
     */
    #[Route('/import', methods: ['POST'], name: 'admin_catalogue_import')]
    public function import(Request $request, CatalogueImporter $importer): Response
    {
        $this->checkToken($request);

        $result = $importer->import($this->getUser());
        if ($result['components'] + $result['tasks'] + $result['translated'] === 0) {
            $this->addFlash('info', 'flash.catalogue.importNothing');
        } else {
            $this->addFlash('success', $this->translator->trans('flash.catalogue.imported', [
                '%components%' => $result['components'],
                '%tasks%' => $result['tasks'],
                '%translated%' => $result['translated'],
            ]));
        }

        return $this->redirectToRoute('admin_catalogue');
    }

    /*
     * ===============================
     * Components
     * ===============================
     */
    #[Route('/component/new', methods: ['GET', 'POST'], name: 'admin_catalogue_component_new')]
    public function newComponent(Request $request, ComponentRepository $components): Response
    {
        $command = new CreateComponentCommand();
        $form = $this->createForm(ComponentType::class, $command);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->nameIsFree($form, $components->findOneByName((string) $command->name), null, 'catalogue.component_exists')) {
            $this->entityManager->persist($this->getUser()->createComponent($command));
            $this->entityManager->flush();
            $this->addFlash('success', 'flash.catalogue.componentSaved');

            return $this->redirectToRoute('admin_catalogue');
        }

        return $this->render('admin/catalogue/component.html.twig', [
            'form' => $form->createView(),
            'component' => null,
            'token' => self::TOKEN,
        ]);
    }

    #[Route('/component/{id<' . self::UUID . '>}', methods: ['GET', 'POST'], name: 'admin_catalogue_component_edit')]
    public function editComponent(Request $request, Component $component, ComponentRepository $components): Response
    {
        $command = UpdateComponentCommand::fromComponent($component);
        $form = $this->createForm(ComponentType::class, $command);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->nameIsFree($form, $components->findOneByName((string) $command->name), $component, 'catalogue.component_exists')) {
            $component->update($command, $this->getUser());
            $this->entityManager->flush();
            $this->addFlash('success', 'flash.catalogue.componentSaved');

            return $this->redirectToRoute('admin_catalogue');
        }

        return $this->render('admin/catalogue/component.html.twig', [
            'form' => $form->createView(),
            'component' => $component,
            'token' => self::TOKEN,
        ]);
    }

    #[Route('/component/{id<' . self::UUID . '>}/delete', methods: ['POST'], name: 'admin_catalogue_component_delete')]
    public function deleteComponent(Request $request, Component $component): Response
    {
        $this->checkToken($request);

        if (! $component->getTasks()->isEmpty()) {
            $this->addFlash('warning', 'flash.catalogue.componentInUse');
        } else {
            $this->entityManager->remove($component);
            $this->entityManager->flush();
            $this->addFlash('success', 'flash.catalogue.componentDeleted');
        }

        return $this->redirectToRoute('admin_catalogue');
    }

    /*
     * ===============================
     * Tasks
     * ===============================
     */
    #[Route('/task/new', methods: ['GET', 'POST'], name: 'admin_catalogue_task_new')]
    public function newTask(Request $request, TaskRepository $tasks, ComponentRepository $components): Response
    {
        $command = new CreateTaskCommand();

        $componentId = (string) $request->query->get('component', '');
        if (preg_match('/^' . self::UUID . '$/', $componentId)) {
            $command->component = $components->find($componentId);
        }

        $form = $this->createForm(TaskType::class, $command);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->nameIsFree($form, $tasks->findOneByName((string) $command->name), null, 'catalogue.task_exists')) {
            $this->entityManager->persist($this->getUser()->createTask($command));
            $this->entityManager->flush();
            $this->addFlash('success', 'flash.catalogue.taskSaved');

            return $this->redirectToRoute('admin_catalogue');
        }

        return $this->render('admin/catalogue/task.html.twig', [
            'form' => $form->createView(),
            'task' => null,
            'inUse' => false,
            'token' => self::TOKEN,
        ]);
    }

    #[Route('/task/{id<' . self::UUID . '>}', methods: ['GET', 'POST'], name: 'admin_catalogue_task_edit')]
    public function editTask(Request $request, Task $task, TaskRepository $tasks, PlanLineRepository $planLines): Response
    {
        $command = UpdateTaskCommand::fromTask($task);
        $form = $this->createForm(TaskType::class, $command);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->nameIsFree($form, $tasks->findOneByName((string) $command->name), $task, 'catalogue.task_exists')) {
            $task->update($command, $this->getUser());
            $this->entityManager->flush();
            $this->addFlash('success', 'flash.catalogue.taskSaved');

            return $this->redirectToRoute('admin_catalogue');
        }

        return $this->render('admin/catalogue/task.html.twig', [
            'form' => $form->createView(),
            'task' => $task,
            'inUse' => $this->isInUse($task, $tasks, $planLines),
            'token' => self::TOKEN,
        ]);
    }

    #[Route('/task/{id<' . self::UUID . '>}/delete', methods: ['POST'], name: 'admin_catalogue_task_delete')]
    public function deleteTask(Request $request, Task $task, TaskRepository $tasks, PlanLineRepository $planLines): Response
    {
        $this->checkToken($request);

        if ($this->isInUse($task, $tasks, $planLines)) {
            // Deleting it would take it out of somebody's history or plan.
            $this->addFlash('warning', 'flash.catalogue.taskInUse');
        } else {
            $this->entityManager->remove($task);
            $this->entityManager->flush();
            $this->addFlash('success', 'flash.catalogue.taskDeleted');
        }

        return $this->redirectToRoute('admin_catalogue');
    }

    /**
     * Whether a task is in somebody's history or in a service plan, so it has to stay.
     */
    private function isInUse(Task $task, TaskRepository $tasks, PlanLineRepository $planLines): bool
    {
        return ($tasks->countMaintenanceUseByTask()[$task->getId()->toString()] ?? 0) > 0 || $planLines->countForTask($task) > 0;
    }

    /**
     * A name may be used once. Keeping the name of the entry being edited is
     * fine, also when an older duplicate of it still exists.
     *
     * @param FormInterface $form
     * @param Component|Task|null $existing the entry that already has the name, if any
     * @param Component|Task|null $edited the entry being edited, null when adding
     * @param string $message
     * @return bool
     */
    private function nameIsFree(FormInterface $form, $existing, $edited, string $message): bool
    {
        if ($existing === null || $existing === $edited) {
            return true;
        }

        if ($edited !== null && mb_strtolower($edited->getName()) === mb_strtolower($existing->getName())) {
            return true;
        }

        $form->get('name')->addError(new FormError($this->translator->trans($message, [], 'validators')));

        return false;
    }

    private function checkToken(Request $request): void
    {
        if (! $this->isCsrfTokenValid(self::TOKEN, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }
}
