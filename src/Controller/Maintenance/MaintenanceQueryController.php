<?php
namespace App\Controller\Maintenance;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\Maintenance\Maintenance;
use App\Controller\Receipt\ReceiptController;
use App\Entity\User\User;
use App\Form\Receipt\AddReceiptsType;
use App\Repository\Bike\BikeRepository;
use App\Repository\Maintenance\MaintenanceRepository;
use App\Workshop\SharedBook;
use Knp\Component\Pager\PaginatorInterface;

class MaintenanceQueryController extends AbstractController
{
    private const PER_PAGE = 20;

    #[Route('/dashboard/maintenance', methods: ['GET'], name: 'maintenance_index')]
    public function index(MaintenanceRepository $maintenances, BikeRepository $bikes, Request $request, PaginatorInterface $paginator): Response
    {
        $dateFrom = $request->query->get('dateFrom', null);
        $dateTo = $request->query->get('dateTo', null);
        $bikeId = $request->query->get('bike', null);
        $bikeId = $bikeId === "" ? null : $bikeId;
        $bike = null;
        if ($bikeId) {
            $bike = $bikes->findOneBy([
                'id' => $bikeId
            ]);
            if ($bike->getOwner() != $this->getUser())
                throw $this->createAccessDeniedException("Bikes can only be shown to their owners.");
        }

        $queryBuilder = $maintenances->getFilteredQuery($dateFrom, $dateTo, $bikeId, $this->getUser());
        $pagination = $paginator->paginate($queryBuilder, $request->query->getInt('page', 1), self::PER_PAGE);

        return $this->render('dashboard/maintenance/index.html.twig', [
            'maintenances' => $pagination,
            'years' => $maintenances->getYearlyTotals($dateFrom, $dateTo, $bikeId, $this->getUser(), $pagination),
            'firstYear' => $maintenances->getFirstYear($this->getUser()),
            'bike' => $bike
        ]);
    }

    #[Route('/dashboard/maintenance/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}', methods: ['GET'], name: 'maintenance_show')]
    public function show(Maintenance $maintenance, SharedBook $book): Response
    {
        if (! $book->canManage($this->getUser(), $maintenance))
            throw $this->createNotFoundException("Maintenances can only be shown to the owners of their bikes and to the workshops that recorded them.");

        return $this->render('dashboard/maintenance/show.html.twig', [
            'maintenance' => $maintenance,
            'isOwner' => SharedBook::owns($this->getUser(), $maintenance->getBike()),
            'token' => MaintenanceCommandController::TOKEN,
            'receiptToken' => ReceiptController::TOKEN,
            'receiptForm' => $this->createForm(AddReceiptsType::class, null, [
                'action' => $this->generateUrl('receipt_add', ['id' => $maintenance->getId()]),
            ])->createView(),
        ]);
    }
}
