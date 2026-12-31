<?php

namespace App\Controller\Maintenance;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\Bike\Bike;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\MaintenanceTask\CreateMaintenanceTaskCommand;
use App\Entity\Task\Task;
use App\Form\Maintenance\MaintenanceType;
use Doctrine\Persistence\ManagerRegistry;

class MaintenanceCommandController extends AbstractController {
    #[Route('/dashboard/maintenance/new', methods: ['GET', 'POST'], name: 'maintenance_new')]
    public function new(ManagerRegistry $doctrine): Response {
		// Maintenance is always on one vehicle: its tasks and its odometer depend on which.
		$bikes = $doctrine->getRepository ( Bike::class )->findBy ( [ 
				'owner' => $this->getUser ()
		], [ 
				'nickname' => 'ASC'
		] );

		if ($bikes === [ ]) {
			$this->addFlash ( 'info', 'flash.bike.addFirst' );

			return $this->redirectToRoute ( 'bike_new' );
		}

		if (count ( $bikes ) === 1) {
			return $this->redirectToRoute ( 'maintenance_new_id', [ 
					'id' => $bikes [0]->getId ()
			] );
		}

		return $this->render ( 'dashboard/maintenance/choose_bike.html.twig', [ 
				'bikes' => $bikes
		] );
    }
    
	#[Route('/dashboard/maintenance/new/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}', methods: ['GET', 'POST'], name: 'maintenance_new_id')]
    public function new_with_id(Request $request, Bike $bike, ManagerRegistry $doctrine): Response {
		if ($bike->getOwner () != $this->getUser ())
			throw $this->createAccessDeniedException("Bikes can only be shown to their owners.");

		$cmc = new CreateMaintenanceCommand ();
		$cmc->bike = $bike;

		// Coming from the due list: the task that is due is already on the form.
		$taskId = ( string ) $request->query->get ( 'task', '' );
		if ($request->isMethod ( 'GET' ) && preg_match ( '/^[a-fA-F0-9]{8}(-[a-fA-F0-9]{4}){3}-[a-fA-F0-9]{12}$/', $taskId )) {
			$task = $doctrine->getRepository ( Task::class )->find ( $taskId );
			if ($task !== null) {
				$cmtc = new CreateMaintenanceTaskCommand ();
				$cmtc->task = $task;
				$cmc->maintenanceTaskCommands = [ $cmtc ];
			}
		}

		return $this->compileForm ( $cmc, $request, $doctrine );
	}

	/**
	 *
	 * @param CreateMaintenanceCommand $cmc
	 * @param Request $request
	 * @return Response
	 */
	private function compileForm(CreateMaintenanceCommand $cmc, Request $request, ManagerRegistry $doctrine): Response {	    
		$form = $this->createForm ( MaintenanceType::class, $cmc, [ 
				'user' => $this->getUser(),
				'bike' => $cmc->bike
		] )->add ( 'saveAndCreateNew', SubmitType::class );

		$form->handleRequest ( $request );

		if ($form->isSubmitted () && $form->isValid ()) {

			$bike = $doctrine->getRepository ( Bike::class )->findOneBy ( [ 
					'id' => $cmc->bike->getId ()
			] );

			$maintenance = $bike->createMaintenance ( $cmc, $this->getUser () );

			$em = $doctrine->getManager ();

			foreach ( $cmc->maintenanceTaskCommands as $cmtc ) {
				$mt = $maintenance->createMaintenanceTask ( $cmtc, $this->getUser () );
				$em->persist ( $mt );
			}

			$em->persist ( $maintenance );
			$em->persist ( $bike );
			$em->flush ();

			$this->addFlash ( 'success', 'flash.maintenance.saved' );

			return $this->redirectToRoute ( 'maintenance_show', array (
					'id' => $maintenance->getId ()
			) );
		}

		return $this->render ( 'dashboard/maintenance/new.html.twig', [ 
				'form' => $form->createView (),
				'showBikeSelecor' => $cmc->bike == null
		] );
	}
}
