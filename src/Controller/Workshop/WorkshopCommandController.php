<?php

namespace App\Controller\Workshop;

use App\Entity\User\User;
use App\Entity\Workshop\CreateWorkshopCommand;
use App\Entity\Workshop\UpdateWorkshopCommand;
use App\Entity\Workshop\VehicleShare;
use App\Entity\Workshop\Workshop;
use App\Form\Workshop\WorkshopType;
use App\Repository\Workshop\WorkshopRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A workshop of one's own: added, renamed, deleted, and opened to riders who
 * get its address.
 */
#[IsGranted('ROLE_USER')]
final class WorkshopCommandController extends AbstractController
{
    private const ID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

    private const ONE = '/dashboard/workshop/{id<'.self::ID.'>}';

    /** The name of the token that protects everything that is done to a workshop. */
    public const TOKEN = 'workshop';

    /**
     * Coming from the form of a service that was not done at home, the way leads back to it.
     */
    #[Route('/dashboard/workshop/new', methods: ['GET', 'POST'], name: 'workshop_new')]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $vehicle = (string) $request->query->get('vehicle', '');
        $vehicle = preg_match('/^'.self::ID.'$/', $vehicle) ? $vehicle : null;

        $command = new CreateWorkshopCommand();
        $form = $this->createForm(WorkshopType::class, $command);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user = $this->rider();
            $workshop = $user->createWorkshop($command);
            // Its owner can choose it for services as well.
            $workshop->addClient($user, $user);
            $entityManager->persist($workshop);
            $entityManager->flush();
            $this->addFlash('success', 'flash.workshop.saved');

            return $vehicle === null
                ? $this->redirectToRoute('workshop_show', ['id' => $workshop->getId()])
                : $this->redirectToRoute('maintenance_new_id', ['id' => $vehicle]);
        }

        return $this->render('dashboard/workshop/form.html.twig', ['form' => $form->createView(), 'workshop' => null]);
    }

    #[Route(self::ONE.'/edit', methods: ['GET', 'POST'], name: 'workshop_edit')]
    public function edit(Request $request, Workshop $workshop, WorkshopRepository $workshops, EntityManagerInterface $entityManager): Response
    {
        $this->denyUnlessOwner($workshop);

        $command = new UpdateWorkshopCommand();
        $command->name = $workshop->getName();
        $form = $this->createForm(WorkshopType::class, $command);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $workshop->update($command, $this->rider());
            $entityManager->flush();
            $this->addFlash('success', 'flash.workshop.saved');

            return $this->redirectToRoute('workshop_show', ['id' => $workshop->getId()]);
        }

        return $this->render('dashboard/workshop/form.html.twig', [
            'form' => $form->createView(),
            'workshop' => $workshop,
            'inUse' => $workshops->isInUse($workshop),
            'token' => self::TOKEN,
        ]);
    }

    /**
     * A place where a service was done stays, because the service says so.
     */
    #[Route(self::ONE.'/delete', methods: ['POST'], name: 'workshop_delete')]
    public function delete(Request $request, Workshop $workshop, WorkshopRepository $workshops, EntityManagerInterface $entityManager): Response
    {
        $this->denyUnlessOwner($workshop);
        $this->checkToken($request);

        if ($workshops->isInUse($workshop)) {
            $this->addFlash('danger', 'flash.workshop.inUse');

            return $this->redirectToRoute('workshop_edit', ['id' => $workshop->getId()]);
        }

        $entityManager->wrapInTransaction(static function () use ($entityManager, $workshop): void {
            $entityManager->createQuery('DELETE FROM '.VehicleShare::class.' s WHERE s.workshop = :workshop')
                ->setParameter('workshop', $workshop->getId(), 'uuid')
                ->execute();
            $entityManager->remove($workshop);
        });
        $this->addFlash('success', 'flash.workshop.deleted');

        return $this->redirectToRoute('workshop_index');
    }

    /**
     * Makes an address for riders, a new one in place of the old, or takes it back.
     */
    #[Route(self::ONE.'/invitation', methods: ['POST'], name: 'workshop_invitation')]
    public function invitation(Request $request, Workshop $workshop, EntityManagerInterface $entityManager): Response
    {
        $this->denyUnlessOwner($workshop);
        $this->checkToken($request);

        if ($request->request->has('stop')) {
            $workshop->stopInviting($this->rider());
            $this->addFlash('success', 'flash.workshop.linkStopped');
        } else {
            $workshop->invite($this->rider());
            $this->addFlash('success', 'flash.workshop.linkMade');
        }
        $entityManager->flush();

        return $this->redirectToRoute('workshop_show', ['id' => $workshop->getId(), '_fragment' => 'invitation']);
    }

    private function denyUnlessOwner(Workshop $workshop): void
    {
        if (! $workshop->isOwnedBy($this->rider())) {
            throw $this->createNotFoundException('Workshops can only be changed by their owners.');
        }
    }

    private function checkToken(Request $request): void
    {
        if (! $this->isCsrfTokenValid(self::TOKEN, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('The form has expired.');
        }
    }

    private function rider(): User
    {
        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
