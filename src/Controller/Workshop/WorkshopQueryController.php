<?php

namespace App\Controller\Workshop;

use App\Controller\Invitation\InvitationController;
use App\Due\DueList;
use App\Entity\Bike\Bike;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use App\Notification\MailSetup;
use App\Repository\Invitation\InvitationRepository;
use App\Repository\Maintenance\MaintenanceRepository;
use App\Repository\Workshop\VehicleShareRepository;
use App\Repository\Workshop\WorkshopRepository;
use App\Workshop\SharedBook;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Workshops: the list, the page of one (for its owner the vehicles it looks
 * after, for a rider what is shared with it), and a shared vehicle as the
 * workshop sees it.
 */
#[IsGranted('ROLE_USER')]
final class WorkshopQueryController extends AbstractController
{
    private const ID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

    #[Route('/{area<dashboard|admin>}/workshop', methods: ['GET'], name: 'workshop_index')]
    public function index(WorkshopRepository $workshops, string $area = 'dashboard'): Response
    {
        $user = $this->rider();
        if ($area === 'admin') {
            return $this->render('dashboard/workshop/index.html.twig', ['own' => $workshops->findBy([], ['name' => 'ASC']), 'visited' => [], 'area' => $area]);
        }

        return $this->render('dashboard/workshop/index.html.twig', [
            'own' => $user->getOwnedWorkshops(),
            'visited' => $user->getWorkshops()->filter(static fn (Workshop $workshop): bool => ! $workshop->isOwnedBy($user)),
            'area' => $area,
        ]);
    }

    #[Route('/{area<dashboard|admin>}/workshop/{id<'.self::ID.'>}', methods: ['GET'], name: 'workshop_show')]
    public function show(Workshop $workshop, VehicleShareRepository $shares, MaintenanceRepository $services, InvitationRepository $invitations, MailSetup $mailSetup, DueList $dueList, string $area = 'dashboard'): Response
    {
        $user = $this->rider();
        if ($area === 'admin' || $workshop->isOwnedBy($user)) {
            $vehicles = [];
            foreach ($shares->withWorkshop($workshop) as $share) {
                $due = $dueList->servicesFor($share->getBike());
                $vehicles[$share->getBike()->getId()->toString()] = [
                    'bike' => $share->getBike(),
                    'next' => $due[0] ?? null,
                    'urgent' => count($dueList->needingAttention($due)),
                ];
            }

            $done = $services->atWorkshop($workshop);
            $mine = array_filter($done, static fn (array $row): bool => SharedBook::owns($user, $row['bike']));

            return $this->render('dashboard/workshop/own.html.twig', [
                'workshop' => $workshop,
                'vehicles' => $vehicles,
                'mine' => $mine,
                // What was done here on any other vehicle: that much the workshop knows anyway.
                'others' => array_diff_key($done, $vehicles, $mine),
                'serviceCount' => array_sum(array_map(static fn (array $row): int => count($row['services']), $done)),
                'isOwner' => $workshop->isOwnedBy($user),
                'area' => $area,
                'token' => WorkshopCommandController::TOKEN,
                'invitations' => $workshop->isOwnedBy($user) ? $invitations->waiting($workshop) : [],
                'mailConfigured' => $mailSetup->isConfigured(),
                'invitationToken' => InvitationController::TOKEN,
            ]);
        }

        if (! $workshop->hasClient($user)) {
            throw $this->createNotFoundException('Workshops can only be shown to their owners and riders.');
        }

        return $this->render('dashboard/workshop/show.html.twig', [
            'workshop' => $workshop,
            'bikes' => $user->getBikes(),
            'shared' => SharingController::ids($shares->ofRider($user, $workshop)),
            'action' => $this->generateUrl('workshop_sharing', ['id' => $workshop->getId()]),
            'token' => WorkshopCommandController::TOKEN,
        ]);
    }

    /**
     * The service book of a shared vehicle, for the workshop.
     */
    #[Route('/dashboard/workshop/{workshop<'.self::ID.'>}/vehicle/{bike<'.self::ID.'>}', methods: ['GET'], name: 'workshop_vehicle')]
    public function vehicle(Workshop $workshop, Bike $bike, SharedBook $book, MaintenanceRepository $services, DueList $dueList): Response
    {
        if (! $book->isOpenTo($this->rider(), $bike, $workshop)) {
            throw $this->createNotFoundException('This vehicle is not shared with this workshop.');
        }

        return $this->render('dashboard/workshop/vehicle.html.twig', [
            'workshop' => $workshop,
            'bike' => $bike,
            'due' => $dueList->servicesFor($bike),
            'services' => array_reverse($services->findForBook($bike)),
            'today' => new \DateTimeImmutable('today'),
            'token' => WorkshopCommandController::TOKEN,
        ]);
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
