<?php

namespace App\Controller\Maintenance;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\Bike\Bike;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Maintenance\UpdateMaintenanceCommand;
use App\Entity\MaintenanceTask\CreateMaintenanceTaskCommand;
use App\Entity\Task\Task;
use App\Entity\Workshop\Workshop;
use App\Form\Maintenance\MaintenanceType;
use App\Log\TaskChecklist;
use App\Receipt\ReceiptStore;
use App\Repository\Maintenance\MaintenanceRepository;
use App\Workshop\SharedBook;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\File\Exception\FileException;

class MaintenanceCommandController extends AbstractController {
	private const ONE = '/dashboard/maintenance/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}';

	/** The name of the token that protects deleting a maintenance entry. */
	public const TOKEN = 'maintenance';

	/** How many of the latest services stand beside the form of a new one. */
	private const LATEST = 3;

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
    public function new_with_id(Request $request, Bike $bike, ManagerRegistry $doctrine, TaskChecklist $checklist, MaintenanceRepository $maintenances, ReceiptStore $receiptStore): Response {
		if (! SharedBook::owns ( $this->getUser (), $bike ))
			throw $this->createAccessDeniedException("Bikes can only be shown to their owners.");

		// A service is always done somewhere, if only at home.
		if ($bike->getOwner ()->getWorkshops ()->isEmpty ()) {
			$this->addFlash ( 'info', 'flash.workshop.addFirst' );
			return $this->redirectToRoute ( 'workshop_new', [ 
					'vehicle' => $bike->getId ()
			] );
		}

		return $this->record ( $request, $bike, null, $doctrine, $checklist, $maintenances, $receiptStore );
	}

	/**
	 * A workshop writes a service into the book of a vehicle that is shared with it.
	 */
	#[Route('/dashboard/workshop/{workshop<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}/vehicle/{bike<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}/service', methods: ['GET', 'POST'], name: 'workshop_service_new')]
	public function newAtWorkshop(Request $request, Workshop $workshop, Bike $bike, SharedBook $book, ManagerRegistry $doctrine, TaskChecklist $checklist, MaintenanceRepository $maintenances, ReceiptStore $receiptStore): Response {
		if (! $book->isOpenTo ( $this->getUser (), $bike, $workshop ))
			throw $this->createNotFoundException ( 'This vehicle is not shared with this workshop.' );

		return $this->record ( $request, $bike, $workshop, $doctrine, $checklist, $maintenances, $receiptStore );
	}

	/**
	 * @param Workshop|null $workshop the workshop that records it, when it is not the owner of the vehicle
	 */
	private function record(Request $request, Bike $bike, ?Workshop $workshop, ManagerRegistry $doctrine, TaskChecklist $checklist, MaintenanceRepository $maintenances, ReceiptStore $receiptStore): Response {

		$command = new CreateMaintenanceCommand ();
		$command->bike = $bike;
		$command->date = new \DateTime ( 'today' );

		// Coming from the due list: the task that is due is already ticked.
		$taskId = ( string ) $request->query->get ( 'task', '' );
		if ($request->isMethod ( 'GET' ) && preg_match ( '/^[a-fA-F0-9]{8}(-[a-fA-F0-9]{4}){3}-[a-fA-F0-9]{12}$/', $taskId )) {
			$task = $doctrine->getRepository ( Task::class )->find ( $taskId );
			if ($task !== null) {
				$done = new CreateMaintenanceTaskCommand ();
				$done->task = $task;
				$command->maintenanceTaskCommands = [ $done ];
			}
		}

		$form = $this->createForm ( MaintenanceType::class, $command, [ 
				'user' => $this->getUser (),
				'recordedBy' => $workshop,
				'receipts' => true
		] );
		$form->handleRequest ( $request );

		if ($form->isSubmitted () && $form->isValid ()) {
			$maintenance = $bike->createMaintenance ( $command, $this->getUser (), $workshop );

			$em = $doctrine->getManager ();
			foreach ( $command->maintenanceTaskCommands as $done ) {
				$em->persist ( $maintenance->createMaintenanceTask ( $done, $this->getUser () ) );
			}
			$em->persist ( $maintenance );

			$receipts = [ ];
			try {
				$receipts = $receiptStore->add ( $maintenance, ( array ) $form->get ( 'receipts' )->getData (), $this->getUser () );
			} catch ( FileException ) {
				// What was typed in is worth more than the photo, which can be added on the next page.
				$this->addFlash ( 'danger', 'flash.receipt.notKept' );
			}
			try {
				$em->flush ();
			} catch ( \Throwable $exception ) {
				$receiptStore->discard ( $receipts );

				throw $exception;
			}
			$this->addFlash ( 'success', 'flash.maintenance.saved' );

			return $this->redirectToRoute ( 'maintenance_show', [ 
					'id' => $maintenance->getId ()
			] );
		}

		$view = $form->createView ();

		return $this->render ( 'dashboard/maintenance/new.html.twig', [ 
				'form' => $view,
				'bike' => $bike,
				'atWorkshop' => $workshop,
				'checklist' => $checklist->of ( $bike, $view ['maintenanceTaskCommands'], true ),
				'services' => $workshop !== null ? [ ] : $maintenances->getFilteredQuery ( null, null, $bike->getId (), $this->getUser () )->setMaxResults ( self::LATEST )->getQuery ()->getResult ()
		] );
	}

	/**
	 * Corrects a maintenance entry and its tasks. The vehicle stays as recorded.
	 */
	#[Route(self::ONE . '/edit', methods: ['GET', 'POST'], name: 'maintenance_edit')]
	public function edit(Request $request, Maintenance $maintenance, SharedBook $book, ManagerRegistry $doctrine, TaskChecklist $checklist): Response {
		$this->denyUnlessManages ( $book, $maintenance );

		$command = UpdateMaintenanceCommand::from ( $maintenance );
		$form = $this->createForm ( MaintenanceType::class, $command, [ 
				'user' => $this->getUser (),
				'workshop' => $maintenance->getWorkshop (),
				'recordedBy' => $maintenance->getRecordedBy ()
		] );
		$form->handleRequest ( $request );

		if ($form->isSubmitted () && $form->isValid ()) {
			$maintenance->update ( $command, $this->getUser () );
			$doctrine->getManager ()->flush ();
			$this->addFlash ( 'success', 'flash.maintenance.updated' );

			return $this->redirectToRoute ( 'maintenance_show', [ 
					'id' => $maintenance->getId ()
			] );
		}

		$view = $form->createView ();

		return $this->render ( 'dashboard/maintenance/edit.html.twig', [ 
				'form' => $view,
				'maintenance' => $maintenance,
				'isOwner' => SharedBook::owns ( $this->getUser (), $maintenance->getBike () ),
				'checklist' => $checklist->of ( $maintenance->getBike (), $view ['maintenanceTaskCommands'], false ),
				'token' => self::TOKEN
		] );
	}

	#[Route(self::ONE . '/delete', methods: ['POST'], name: 'maintenance_delete')]
	public function delete(Request $request, Maintenance $maintenance, SharedBook $book, ManagerRegistry $doctrine, ReceiptStore $receiptStore): Response {
		$this->denyUnlessManages ( $book, $maintenance );

		if (! $this->isCsrfTokenValid ( self::TOKEN, ( string ) $request->request->get ( '_token' ) )) {
			throw $this->createAccessDeniedException ( 'The form has expired.' );
		}

		$bike = $maintenance->getBike ();
		$workshop = $maintenance->getRecordedBy ();
		$receipts = $maintenance->getReceipts ()->toArray ();
		// The vehicle lets go of it first; its tasks and receipts go with it.
		$bike->removeMaintenance ( $maintenance );
		$em = $doctrine->getManager ();
		$em->remove ( $maintenance );
		$em->flush ();
		$receiptStore->discard ( $receipts );
		$this->addFlash ( 'success', 'flash.maintenance.deleted' );

		if (! SharedBook::owns ( $this->getUser (), $bike )) {
			return $this->redirectToRoute ( 'workshop_vehicle', [ 
					'workshop' => $workshop->getId (),
					'bike' => $bike->getId ()
			] );
		}

		return $this->redirectToRoute ( 'maintenance_index', [ 
				'bike' => $bike->getId ()
		] );
	}

	/**
	 * As on the page that shows it: to anyone else the entry does not exist.
	 */
	private function denyUnlessManages(SharedBook $book, Maintenance $maintenance): void {
		if (! $book->canManage ( $this->getUser (), $maintenance ))
			throw $this->createNotFoundException ( "Maintenances can only be shown to the owners of their bikes and to the workshops that recorded them." );
	}
}
