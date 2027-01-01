<?php
namespace App\Controller\Bike;

use App\Due\DueList;
use App\Entity\Bike\Bike;
use App\Notification\OverviewBuilder;
use App\Repository\Maintenance\MaintenanceRepository;
use App\Repository\Refueling\RefuelingRepository;
use App\Repository\Workshop\VehicleShareRepository;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The vehicles of a rider, and the pages about one of them: an overview, its
 * fuel, its services and its details. The fifth, its service plan, is in
 * ServicePlanController.
 */
class BikeQueryController extends AbstractController
{
    private const ONE = '/dashboard/bike/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}';

    private const PER_PAGE = 20;

    /** The overview lists what needs attention, and the next items until there are this many. */
    private const DUE = 4;

    /** How many of the latest services the overview shows. */
    private const SERVICES = 3;

    #[Route('/dashboard/bike', methods: ['GET'], name: 'bike_index')]
    public function index(): Response
    {
        return $this->render('dashboard/bike/index.html.twig', [
            'bikes' => $this->getUser()->getBikes(),
        ]);
    }

    #[Route(self::ONE, methods: ['GET'], name: 'bike_show')]
    public function show(Bike $bike, MaintenanceRepository $maintenances, DueList $dueList, OverviewBuilder $overview): Response
    {
        $this->denyUnlessOwner($bike);

        $today = new \DateTimeImmutable('today');
        $items = $dueList->forBike($bike, $today);
        $year = new \DateTimeImmutable($today->format('Y-01-01'));

        return $this->render('dashboard/bike/show.html.twig', [
            'bike' => $bike,
            'due' => array_slice($items, 0, max(self::DUE, count($dueList->needingAttention($items)))),
            'followed' => count($items),
            'services' => $maintenances->getFilteredQuery(null, null, $bike->getId(), $this->getUser())->setMaxResults(self::SERVICES)->getQuery()->getResult(),
            'costsThisYear' => $overview->figures($bike, $year, $year->modify('+1 year'))->totalCost(),
            'today' => $today,
        ]);
    }

    #[Route(self::ONE . '/fuel', methods: ['GET'], name: 'bike_fuel')]
    public function fuel(Bike $bike, RefuelingRepository $refuelings, PaginatorInterface $paginator, Request $request): Response
    {
        $this->denyUnlessOwner($bike);

        $shown = $paginator->paginate($refuelings->getFilteredQuery(null, null, $bike->getId(), $this->getUser()), $request->query->getInt('page', 1), self::PER_PAGE);

        return $this->render('dashboard/bike/fuel.html.twig', [
            'bike' => $bike,
            'refuelings' => $shown,
            'months' => $refuelings->getMonthlyTotals(null, null, $bike->getId(), $this->getUser(), $shown),
        ]);
    }

    #[Route(self::ONE . '/services', methods: ['GET'], name: 'bike_services')]
    public function services(Bike $bike, MaintenanceRepository $maintenances, PaginatorInterface $paginator, Request $request): Response
    {
        $this->denyUnlessOwner($bike);

        $shown = $paginator->paginate($maintenances->getFilteredQuery(null, null, $bike->getId(), $this->getUser()), $request->query->getInt('page', 1), self::PER_PAGE);

        return $this->render('dashboard/bike/services.html.twig', [
            'bike' => $bike,
            'maintenances' => $shown,
            'years' => $maintenances->getYearlyTotals(null, null, $bike->getId(), $this->getUser(), $shown),
        ]);
    }

    #[Route(self::ONE . '/details', methods: ['GET'], name: 'bike_details')]
    public function details(Bike $bike, VehicleShareRepository $shares): Response
    {
        $this->denyUnlessOwner($bike);

        return $this->render('dashboard/bike/details.html.twig', ['bike' => $bike, 'shares' => $shares->ofVehicle($bike)]);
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

    private function denyUnlessOwner(Bike $bike): void
    {
        if ($bike->getOwner() != $this->getUser()) {
            throw $this->createAccessDeniedException("Bikes can only be shown to their owners.");
        }
    }
}
