<?php

namespace App\Controller\Refueling;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\Bike\Bike;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Refueling\Refueling;
use App\Entity\Refueling\UpdateRefuelingCommand;
use App\Refueling\PumpFigures;
use App\Refueling\RefuelingChain;
use App\Form\Refueling\RefuelingType;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Form\FormError;
use Symfony\Contracts\Translation\TranslatorInterface;

class RefuelingCommandController extends AbstractController {
	private const UUID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';
	private const ONE = '/dashboard/refueling/{id<' . self::UUID . '>}';

	/** The name of the token that protects deleting a refuelling. */
	public const TOKEN = 'refueling';

	#[Route('/dashboard/refueling/new', methods: ['GET', 'POST'], name: 'refueling_new')]
    public function new(Request $request, ManagerRegistry $doctrine, TranslatorInterface $translator, RefuelingChain $chain): Response {
		$bikes = $this->getUser ()->getBikes ()->toArray ();
		if ($bikes === [ ]) {
			$this->addFlash ( 'info', 'flash.refueling.vehicleFirst' );

			return $this->redirectToRoute ( 'bike_new' );
		}

		// The vehicle that was refuelled last is the likeliest one to be refuelled now.
		usort ( $bikes, static fn (Bike $a, Bike $b): int => $b->getLastRefueling ()?->getDate () <=> $a->getLastRefueling ()?->getDate () );

		$crc = new CreateRefuelingCommand ();
		$crc->bike = $bikes [0];

		return $this->compileForm ( $crc, $request, $doctrine, $translator, $chain );
	}

	#[Route('/dashboard/refueling/new/{id<' . self::UUID . '>}', methods: ['GET', 'POST'], name: 'refueling_new_id')]
	public function new_with_id(Request $request, Bike $bike, ManagerRegistry $doctrine, TranslatorInterface $translator, RefuelingChain $chain): Response {
		$this->denyUnlessOwner ( $bike );

		$crc = new CreateRefuelingCommand ();
		$crc->bike = $bike;

		return $this->compileForm ( $crc, $request, $doctrine, $translator, $chain, $bike );
	}

	/**
	 * Corrects a refuelling. The vehicle and the place stay as recorded.
	 */
	#[Route(self::ONE . '/edit', methods: ['GET', 'POST'], name: 'refueling_edit')]
	public function edit(Request $request, Refueling $refueling, RefuelingChain $chain): Response {
		$bike = $refueling->getBike ();
		$this->denyUnlessOwner ( $bike );

		$command = UpdateRefuelingCommand::from ( $refueling, $chain->followsOn ( $refueling ) );
		$form = $this->createForm ( RefuelingType::class, $command, [ 
				'user' => $this->getUser (),
				'vehicle_fixed' => true
		] );
		$form->handleRequest ( $request );

		if ($form->isSubmitted () && $form->isValid ()) {
			$chain->correct ( $refueling, $command, $this->getUser () );
			$this->addFlash ( 'success', 'flash.refueling.updated' );

			return $this->redirectToRoute ( 'refueling_index', [ 
					'bike' => $bike->getId ()
			] );
		}

		return $this->render ( 'dashboard/refueling/edit.html.twig', [ 
				'form' => $form->createView (),
				'refueling' => $refueling,
				'bike' => $bike,
				'figures' => PumpFigures::forCorrection ( $refueling ),
				'token' => self::TOKEN
		] );
	}

	#[Route(self::ONE . '/delete', methods: ['POST'], name: 'refueling_delete')]
	public function delete(Request $request, Refueling $refueling, RefuelingChain $chain): Response {
		$bike = $refueling->getBike ();
		$this->denyUnlessOwner ( $bike );

		if (! $this->isCsrfTokenValid ( self::TOKEN, ( string ) $request->request->get ( '_token' ) )) {
			throw $this->createAccessDeniedException ( 'The form has expired.' );
		}

		$chain->remove ( $refueling, $this->getUser () );
		$this->addFlash ( 'success', 'flash.refueling.deleted' );

		return $this->redirectToRoute ( 'refueling_index', [ 
				'bike' => $bike->getId ()
		] );
	}

	private function denyUnlessOwner(Bike $bike): void {
		if ($bike->getOwner () != $this->getUser ())
			throw $this->createAccessDeniedException ( "Bikes can only be shown to their owners." );
	}

	/**
	 *
	 * @param CreateRefuelingCommand $crc
	 * @param Request $request
	 * @param Bike|null $shortcut the vehicle whose own form this is, for a shortcut on a phone
	 * @return Response
	 */
	private function compileForm(CreateRefuelingCommand $crc, Request $request, ManagerRegistry $doctrine, TranslatorInterface $translator, RefuelingChain $chain, ?Bike $shortcut = null): Response {
		$crc->datetime = new \DateTime ( 'today' );
		$crc->isTankFull = true;
		$crc->isNotBreakingContinuum = true;

		$form = $this->createForm ( RefuelingType::class, $crc, ['user' => $this->getUser()] );

		$form->handleRequest ( $request );

		if ($form->isSubmitted () && $form->isValid ()) {
			try {
				$bike = $doctrine->getRepository ( Bike::class )->findOneBy ( [ 
						'id' => $crc->bike->getId ()
				] );

				// One entered for a day in the past is put where it belongs among the others.
				$refueling = $chain->add ( $bike, $crc, $this->getUser () );

				// Says what this tank came to, when there is a fill-up before it to measure from.
				$consumption = $refueling->getConsumption ();
				$this->addFlash ( 'success', $consumption === null ? $translator->trans ( 'flash.refueling.saved' ) : $translator->trans ( 'flash.refueling.savedWithConsumption', [ 
						'%consumption%' => (new \NumberFormatter ( $request->getLocale (), \NumberFormatter::DECIMAL ))->format ( round ( $consumption, 2 ) )
				] ) );

				return $this->redirectToRoute ( 'refueling_index', ["bike"=>$bike->getId()] );
			} catch ( \Exception $exception ) {
				if (stripos ( $exception->getMessage (), 'odometer' ) !== false) {
					$form->get ( 'odometer' )->addError ( new FormError ( $exception->getMessage () ) );
				} else {
					$form->addError ( new FormError ( $exception->getMessage () ) );
				}
			}
		}

		return $this->render ( 'dashboard/refueling/new.html.twig', [ 
				'form' => $form->createView (),
				'shortcut' => $shortcut
		] );
	}
}
