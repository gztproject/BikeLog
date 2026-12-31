<?php
namespace App\Controller\Bike;

use App\Due\DueList;
use App\Entity\Bike\Bike;
use App\Repository\Maintenance\MaintenanceRepository;
use App\Repository\Refueling\RefuelingRepository;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class BikeQueryController extends AbstractController
{
    /** How many of the next due items the vehicle page lists. */
    private const UPCOMING = 6;

    #[Route('/dashboard/bike', methods: ['GET'], name: 'bike_index')]
    public function index(PaginatorInterface $paginator): Response
    {
        $user = $this->getUser();
        $myBikes = $user->getBikes();

        $pagination = $paginator->paginate($myBikes);
        return $this->render('dashboard/bike/index.html.twig', [
            'bikes' => $pagination
        ]);
    }

    /**
     * Finds and displays the bike entity.
     */
    #[Route('/dashboard/bike/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}', methods: ['GET'], name: 'bike_show')]
    public function show(Bike $bike, RefuelingRepository $refuelingRepo, MaintenanceRepository $maintenanceRepo, DueList $dueList): Response
    {
        if ($bike->getOwner() != $this->getUser())
            throw $this->createAccessDeniedException("Bikes can only be shown to their owners.");

        $refuelings = $refuelingRepo
            ->getFilteredQuery(null, null, $bike->getId(), $this->getUser())
            ->getQuery()
            ->getResult();

        $maintenances = $maintenanceRepo
            ->getFilteredQuery(null, null, $bike->getId(), $this->getUser())
            ->getQuery()
            ->getResult();

        $dueItems = $dueList->forBike($bike);

        return $this->render('dashboard/bike/show.html.twig', [
            'bike' => $bike,
            'refuelings' => $refuelings,
            'refuelingMonths' => $refuelingRepo->getMonthlyTotals(null, null, $bike->getId(), $this->getUser(), $refuelings),
            'maintenances' => $maintenances,
            'dueAlerts' => $dueList->needingAttention($dueItems),
            'dueUpcoming' => array_slice($dueItems, 0, self::UPCOMING),
            'today' => new \DateTimeImmutable('today'),
        ]);
    }

    /**
     *
     * @deprecated since 0.0.4
     */
    #[Route('/dashboard/bike/list', methods: ['GET'], name: 'bike_list')]
    public function list(): JsonResponse
    {
        $user = $this->getUser();
        $myBikes = $user->getBikes();

        $orgDataArray = array();

        foreach ($myBikes as $bike) {
            $dto = [
                'id' => $bike->getId(),
                'name' => $bike->getName()
            ];
            array_push($orgDataArray, $dto);
        }

        return new JsonResponse(array(
            array(
                'status' => 'ok',
                'data' => array(
                    'bikes' => $orgDataArray
                )
            )
        ));
    }
}
