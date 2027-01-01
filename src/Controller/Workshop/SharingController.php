<?php

namespace App\Controller\Workshop;

use App\Entity\Bike\Bike;
use App\Entity\User\User;
use App\Entity\Workshop\VehicleShare;
use App\Entity\Workshop\Workshop;
use App\Repository\Workshop\VehicleShareRepository;
use App\Repository\Workshop\WorkshopRepository;
use App\Workshop\SharedBook;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A rider shares vehicles with a workshop: at first through the address the
 * workshop gave them, later on its page.
 */
#[IsGranted('ROLE_USER')]
final class SharingController extends AbstractController
{
    private const ID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

    private const ONE = '/dashboard/workshop/{id<'.self::ID.'>}';

    /**
     * Opening the address changes nothing. Saving the vehicles does.
     */
    #[Route('/dashboard/workshop/join/{code<[a-f0-9]{32}>}', methods: ['GET', 'POST'], name: 'workshop_join')]
    public function join(Request $request, string $code, WorkshopRepository $workshops, VehicleShareRepository $shares, SharedBook $book): Response
    {
        $rider = $this->rider();
        $workshop = $workshops->inviting($code);
        if ($workshop === null) {
            $this->addFlash('danger', 'flash.workshop.linkOld');

            return $this->redirectToRoute('workshop_index');
        }
        if ($workshop->isOwnedBy($rider)) {
            $this->addFlash('info', 'flash.workshop.linkOwn');

            return $this->redirectToRoute('workshop_show', ['id' => $workshop->getId()]);
        }
        if ($request->isMethod('POST')) {
            return $this->save($request, $workshop, $book);
        }

        return $this->render('dashboard/workshop/join.html.twig', [
            'workshop' => $workshop,
            'bikes' => $rider->getBikes(),
            'shared' => self::ids($shares->ofRider($rider, $workshop)),
            'action' => $this->generateUrl('workshop_join', ['code' => $code]),
            'token' => WorkshopCommandController::TOKEN,
        ]);
    }

    #[Route(self::ONE.'/sharing', methods: ['POST'], name: 'workshop_sharing')]
    public function change(Request $request, Workshop $workshop, SharedBook $book): Response
    {
        $this->denyUnlessClient($workshop);

        return $this->save($request, $workshop, $book);
    }

    #[Route(self::ONE.'/leave', methods: ['POST'], name: 'workshop_leave')]
    public function leave(Request $request, Workshop $workshop, SharedBook $book): Response
    {
        $this->denyUnlessClient($workshop);
        $this->checkToken($request);
        $book->leave($this->rider(), $workshop);
        $this->addFlash('success', 'flash.workshop.left');

        return $this->redirectToRoute('workshop_index');
    }

    /**
     * The workshop stops looking after a vehicle.
     */
    #[Route('/dashboard/workshop/{workshop<'.self::ID.'>}/vehicle/{bike<'.self::ID.'>}/give-back', methods: ['POST'], name: 'workshop_give_back')]
    public function giveBack(Request $request, Workshop $workshop, Bike $bike, SharedBook $book): Response
    {
        if (! $book->isOpenTo($this->rider(), $bike, $workshop)) {
            throw $this->createNotFoundException('This vehicle is not shared with this workshop.');
        }
        $this->checkToken($request);
        $book->giveBack($bike, $workshop);
        $this->addFlash('success', 'flash.workshop.givenBack');

        return $this->redirectToRoute('workshop_show', ['id' => $workshop->getId()]);
    }

    /**
     * @param list<VehicleShare> $shares
     *
     * @return list<string> the ids of the vehicles
     */
    public static function ids(array $shares): array
    {
        return array_map(static fn (VehicleShare $share): string => $share->getBike()->getId()->toString(), $shares);
    }

    private function save(Request $request, Workshop $workshop, SharedBook $book): Response
    {
        $this->checkToken($request);
        $chosen = array_values(array_filter($request->request->all('vehicles'), is_string(...)));
        $book->share($this->rider(), $workshop, $chosen);
        $this->addFlash('success', $chosen === [] ? 'flash.workshop.sharedNone' : 'flash.workshop.shared');

        return $this->redirectToRoute('workshop_show', ['id' => $workshop->getId()]);
    }

    private function denyUnlessClient(Workshop $workshop): void
    {
        $rider = $this->rider();
        if ($workshop->isOwnedBy($rider) || ! $workshop->hasClient($rider)) {
            throw $this->createNotFoundException('Only its riders share vehicles with a workshop.');
        }
    }

    private function checkToken(Request $request): void
    {
        if (! $this->isCsrfTokenValid(WorkshopCommandController::TOKEN, (string) $request->request->get('_token'))) {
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
