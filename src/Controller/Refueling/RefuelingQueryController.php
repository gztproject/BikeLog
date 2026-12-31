<?php

namespace App\Controller\Refueling;

use App\Repository\Refueling\RefuelingRepository;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Repository\Bike\BikeRepository;
use Symfony\Component\Routing\Attribute\Route;

class RefuelingQueryController extends AbstractController {
	private const PER_PAGE = 20;

	#[Route('/dashboard/refueling', methods: ['GET'], name: 'refueling_index')]
	public function index(RefuelingRepository $refuelings, BikeRepository $bikes, Request $request, PaginatorInterface $paginator): Response {
		$dateFrom = $request->query->get ( 'dateFrom', null );
		$dateTo = $request->query->get ( 'dateTo', null );
		$bikeId = $request->query->get ( 'bike', null );
		$bikeId = $bikeId === "" ? null : $bikeId;
		$bike = null;
		if ($bikeId) {
			$bike = $bikes->findOneBy ( [ 
					'id' => $bikeId
			] );
			if ($bike->getOwner () != $this->getUser ())
				throw $this->createAccessDeniedException("Bikes can only be shown to their owners.");
		}
				
		$myRefuelings = $refuelings->getFilteredQuery ( $dateFrom, $dateTo, $bikeId, $this->getUser () );
		

		$pagination = $paginator->paginate ( $myRefuelings, $request->query->getInt ( 'page', 1 ), self::PER_PAGE );
		return $this->render ( 'dashboard/refueling/index.html.twig', [ 
				'refuelings' => $pagination,
				'months' => $refuelings->getMonthlyTotals ( $dateFrom, $dateTo, $bikeId, $this->getUser (), $pagination ),
				'firstYear' => $refuelings->getFirstYear ( $this->getUser () ),
				'bike' => $bike
		] );
	}
}
