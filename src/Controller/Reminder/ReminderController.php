<?php
namespace App\Controller\Reminder;

use App\Due\DueItem;
use App\Due\DueList;
use App\Entity\Bike\Bike;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderCommand;
use App\Entity\Reminder\ReminderDoneCommand;
use App\Form\Reminder\ReminderDoneType;
use App\Form\Reminder\ReminderType;
use App\Repository\Reminder\ReminderRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Reminders: what an owner wants to be told about a vehicle besides its
 * service plan, such as registration, inspection and insurance.
 */
class ReminderController extends AbstractController
{
    private const UUID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

    private const ONE = '/dashboard/reminder/{id<' . self::UUID . '>}';

    /** The token of the delete buttons; the forms carry their own. */
    private const TOKEN = 'reminder';

    public function __construct(private EntityManagerInterface $entityManager, private DueList $dueList)
    {
    }

    #[Route('/dashboard/reminder', methods: ['GET'], name: 'reminder_index')]
    public function index(Request $request, ReminderRepository $reminders): Response
    {
        $bike = $this->ownBike((string) $request->query->get('bike', ''));

        // The due list already has the active ones in the order of urgency.
        $active = [];
        foreach ($this->dueList->forOwner($this->getUser()) as $item) {
            if ($item->isReminder() && ($bike === null || $item->bike === $bike)) {
                $active[] = $item;
            }
        }

        $finished = [];
        $totalCost = 0.0;
        foreach ($reminders->findForOwner($this->getUser()) as $reminder) {
            if ($bike !== null && $reminder->getBike() !== $bike) {
                continue;
            }
            $totalCost += $reminder->getTotalCost();
            if (! $reminder->isActive()) {
                $finished[] = $reminder;
            }
        }
        usort($finished, static fn (Reminder $left, Reminder $right): int => $right->getCompletedOn() <=> $left->getCompletedOn());

        return $this->render('dashboard/reminder/index.html.twig', [
            'bike' => $bike,
            'bikes' => $this->ownBikes(),
            'items' => $active,
            'finished' => $finished,
            'totalCost' => $totalCost,
            'today' => new DateTimeImmutable('today'),
            'token' => self::TOKEN,
        ]);
    }

    #[Route('/dashboard/reminder/new', methods: ['GET', 'POST'], name: 'reminder_new')]
    public function new(Request $request): Response
    {
        $bikes = $this->ownBikes();
        if ($bikes === []) {
            $this->addFlash('warning', 'flash.reminder.vehicleFirst');

            return $this->redirectToRoute('bike_new');
        }

        $command = new ReminderCommand();
        $command->bike = $this->ownBike((string) $request->query->get('bike', '')) ?? (count($bikes) === 1 ? $bikes[0] : null);

        $form = $this->createForm(ReminderType::class, $command, ['bikes' => $bikes]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $reminder = $command->bike->createReminder($command, $this->getUser());
            $this->entityManager->persist($reminder);
            $this->entityManager->flush();
            $this->addFlash('success', 'flash.reminder.saved');

            return $this->redirectToRoute('reminder_index');
        }

        return $this->render('dashboard/reminder/form.html.twig', [
            'form' => $form->createView(),
            'reminder' => null,
            'suggestedTitles' => ReminderType::SUGGESTED_TITLES,
        ]);
    }

    #[Route(self::ONE . '/edit', methods: ['GET', 'POST'], name: 'reminder_edit')]
    public function edit(Request $request, Reminder $reminder): Response
    {
        $this->denyUnlessOwner($reminder);

        $command = ReminderCommand::fromReminder($reminder);
        // A reminder stays with its vehicle; the list offers only that one.
        $form = $this->createForm(ReminderType::class, $command, ['bikes' => [$reminder->getBike()]]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $reminder->update($command, $this->getUser());
            $this->entityManager->flush();
            $this->addFlash('success', 'flash.reminder.saved');

            return $this->redirectToRoute('reminder_index');
        }

        return $this->render('dashboard/reminder/form.html.twig', [
            'form' => $form->createView(),
            'reminder' => $reminder,
            'suggestedTitles' => ReminderType::SUGGESTED_TITLES,
        ]);
    }

    /**
     * Records that a reminder was done and says when it is due next.
     */
    #[Route(self::ONE . '/done', methods: ['GET', 'POST'], name: 'reminder_done')]
    public function done(Request $request, Reminder $reminder): Response
    {
        $this->denyUnlessOwner($reminder);

        if (! $reminder->isActive()) {
            $this->addFlash('warning', 'flash.reminder.alreadyFinished');

            return $this->redirectToRoute('reminder_index');
        }

        $today = new DateTimeImmutable('today');
        $command = new ReminderDoneCommand();
        $command->date = $today;
        $command->nextDueDate = $reminder->suggestNextDueDate($today);

        $form = $this->createForm(ReminderDoneType::class, $command);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $event = $reminder->markDone($command, $this->getUser());
            $this->entityManager->persist($event);
            $this->entityManager->flush();
            $this->addFlash('success', $reminder->isActive() ? 'flash.reminder.doneAndNext' : 'flash.reminder.doneAndFinished');

            return $this->redirectToRoute('reminder_index');
        }

        return $this->render('dashboard/reminder/done.html.twig', [
            'form' => $form->createView(),
            'reminder' => $reminder,
            'item' => $this->dueList->forReminder($reminder),
        ]);
    }

    #[Route(self::ONE . '/delete', methods: ['POST'], name: 'reminder_delete')]
    public function delete(Request $request, Reminder $reminder): Response
    {
        $this->denyUnlessOwner($reminder);

        if (! $this->isCsrfTokenValid(self::TOKEN, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('The form has expired.');
        }

        $reminder->getBike()->removeReminder($reminder);
        $this->entityManager->remove($reminder);
        $this->entityManager->flush();
        $this->addFlash('success', 'flash.reminder.deleted');

        return $this->redirectToRoute('reminder_index');
    }

    private function denyUnlessOwner(Reminder $reminder): void
    {
        if ($reminder->getBike()->getOwner() != $this->getUser()) {
            throw $this->createAccessDeniedException('Reminders can only be shown to the owner of the vehicle.');
        }
    }

    /**
     *
     * @return Bike[]
     */
    private function ownBikes(): array
    {
        $bikes = $this->getUser()->getBikes()->toArray();
        usort($bikes, static fn (Bike $left, Bike $right): int => strcasecmp((string) $left->getName(), (string) $right->getName()));

        return $bikes;
    }

    /**
     * The owner's vehicle with this id, or null: somebody else's vehicle is
     * treated like one that does not exist.
     */
    private function ownBike(string $id): ?Bike
    {
        if ($id === '') {
            return null;
        }

        foreach ($this->getUser()->getBikes() as $bike) {
            if ($bike->getId()->toString() === strtolower($id)) {
                return $bike;
            }
        }

        return null;
    }
}
