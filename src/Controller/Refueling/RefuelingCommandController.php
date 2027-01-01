<?php

namespace App\Controller\Refueling;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\Bike\Bike;
use App\Controller\PumpStop\PumpPhotoController;
use App\Entity\PumpStop\PumpPhoto;
use App\Entity\PumpStop\PumpStop;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Refueling\Refueling;
use App\Entity\Refueling\UpdateRefuelingCommand;
use App\PumpStop\LastVehicles;
use App\PumpStop\Problem;
use App\PumpStop\PumpStopJson;
use App\PumpStop\PumpStops;
use App\Refueling\EuroRates;
use App\Refueling\PumpFigures;
use App\Refueling\RefuelingChain;
use App\Form\Refueling\RefuelingType;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class RefuelingCommandController extends AbstractController {
	private const UUID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';
	private const ONE = '/dashboard/refueling/{id<' . self::UUID . '>}';

	/** The name of the token that protects deleting a refuelling. */
	public const TOKEN = 'refueling';

	public function __construct(private readonly EuroRates $rates) {
	}

	#[Route('/dashboard/refueling/new', methods: ['GET', 'POST'], name: 'refueling_new')]
    public function new(Request $request, ManagerRegistry $doctrine, TranslatorInterface $translator, RefuelingChain $chain, LastVehicles $lastVehicles): Response {
		$bikes = $this->getUser ()->getBikes ();
		if ($bikes->isEmpty ()) {
			$this->addFlash ( 'info', 'flash.refueling.vehicleFirst' );

			return $this->redirectToRoute ( 'bike_new' );
		}

		// Those that were refuelled last are the likeliest ones to be refuelled now.
		$last = $lastVehicles->of ( $this->getUser () );
		$first = array_values ( array_filter ( array_column ( $last, 'vehicle' ) ) ) [0] ?? null;
		$bike = $bikes->filter ( static fn (Bike $bike): bool => ( string ) $bike->getId () === $first )->first () ?: $bikes->first ();

		return $this->compileForm ( $this->newCommand ( $bike ), $request, $doctrine, $translator, $chain, last: $last );
	}

	#[Route('/dashboard/refueling/new/{id<' . self::UUID . '>}', methods: ['GET', 'POST'], name: 'refueling_new_id')]
	public function new_with_id(Request $request, Bike $bike, ManagerRegistry $doctrine, TranslatorInterface $translator, RefuelingChain $chain): Response {
		$this->denyUnlessOwner ( $bike );

		return $this->compileForm ( $this->newCommand ( $bike ), $request, $doctrine, $translator, $chain, $bike );
	}

	/**
	 * Corrects a stop at a pump that waits, on the form it was entered with.
	 */
	#[Route('/dashboard/refueling/waiting/{id<' . self::UUID . '>}', methods: ['GET'], name: 'refueling_waiting')]
	public function waiting(PumpStop $stop, PumpStops $pumpStops): Response {
		if (! $stop->isOf ( $this->getUser () ))
			throw $this->createAccessDeniedException ( 'This stop was entered by somebody else.' );
		if (! $stop->isWaiting () || $this->getUser ()->getBikes ()->isEmpty ())
			return $this->redirectToRoute ( 'waiting_index' );

		$command = $this->newCommand ( $this->getUser ()->getBikes ()->first () );

		return $this->page ( $this->createForm ( RefuelingType::class, $command, ['user' => $this->getUser (), 'stop' => $stop] ), stop: [ 
				'stop' => PumpStopJson::write ( $stop ),
				'problems' => $stop->isWithoutFigures () ? [ ] : $pumpStops->problems ( $stop, true ),
				'photos' => $this->addressesOf ( $stop->getPhotos () )
		] );
	}

	/**
	 * Corrects all refuellings of a stop at a pump at once: a wrong reading
	 * of the pump is wrong for the vehicle before it and the one after it.
	 */
	#[Route(self::ONE . '/together', methods: ['GET'], name: 'refueling_together')]
	public function together(Refueling $refueling, PumpStops $pumpStops): Response {
		$this->denyUnlessOwner ( $refueling->getBike () );
		$stop = $pumpStops->behind ( $refueling );
		if ($stop === null)
			return $this->redirectToRoute ( 'refueling_edit', [ 
					'id' => $refueling->getId ()
			] );

		$figures = [ ];
		foreach ( $stop->getOwnTurns () as $turn )
			$figures [( string ) $turn->getBike ()->getId ()] = PumpFigures::forCorrection ( $turn->getRefueling () );

		return $this->page ( $this->createForm ( RefuelingType::class, $this->newCommand ( $refueling->getBike () ), ['user' => $this->getUser ()] ), stop: [ 
				'stop' => PumpStopJson::write ( $stop ),
				'problems' => [ ],
				'corrects' => true,
				'figures' => $figures,
				'photos' => $this->addressesOf ( $stop->getPhotos () )
		] );
	}

	/**
	 * The codes with which the others who were at the pump get their part.
	 */
	#[Route(self::ONE . '/share', methods: ['GET'], name: 'refueling_share')]
	public function share(Refueling $refueling, PumpStops $pumpStops): Response {
		$this->denyUnlessOwner ( $refueling->getBike () );
		$stop = $pumpStops->behind ( $refueling );
		if ($stop === null || count ( $stop->getOwnTurns () ) === $stop->getTurns ()->count ())
			return $this->redirectToRoute ( 'refueling_edit', [ 
					'id' => $refueling->getId ()
			] );

		return $this->render ( 'dashboard/refueling/share.html.twig', [ 
				'stop' => PumpStopJson::write ( $stop )
		] );
	}

	/**
	 * Corrects a refuelling. The vehicle and the place stay as recorded.
	 */
	#[Route(self::ONE . '/edit', methods: ['GET', 'POST'], name: 'refueling_edit')]
	public function edit(Request $request, Refueling $refueling, RefuelingChain $chain, PumpStops $pumpStops): Response {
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
				'stop' => $pumpStops->behind ( $refueling ),
				'photos' => $pumpStops->photosOf ( $refueling ),
				'photosToken' => PumpPhotoController::TOKEN,
				'rates' => $this->rates->of ( $this->getUser () ),
				'token' => self::TOKEN
		] );
	}

	#[Route(self::ONE . '/delete', methods: ['POST'], name: 'refueling_delete')]
	public function delete(Request $request, Refueling $refueling, PumpStops $pumpStops): Response {
		$bike = $refueling->getBike ();
		$this->denyUnlessOwner ( $bike );

		if (! $this->isCsrfTokenValid ( self::TOKEN, ( string ) $request->request->get ( '_token' ) )) {
			throw $this->createAccessDeniedException ( 'The form has expired.' );
		}

		$pumpStops->delete ( $refueling, $this->getUser () );
		$this->addFlash ( 'success', 'flash.refueling.deleted' );

		return $this->redirectToRoute ( 'refueling_index', [ 
				'bike' => $bike->getId ()
		] );
	}

	/**
	 * @param iterable<PumpPhoto> $photos
	 * @return list<array{id: string, url: string}>
	 */
	private function addressesOf(iterable $photos): array {
		$addresses = [ ];
		foreach ( $photos as $photo )
			$addresses [] = [ 
					'id' => ( string ) $photo->getId (),
					'url' => $this->generateUrl ( 'pump_photo_show', ['id' => $photo->getId ()] )
			];

		return $addresses;
	}

	private function denyUnlessOwner(Bike $bike): void {
		if ($bike->getOwner () != $this->getUser ())
			throw $this->createAccessDeniedException ( "Bikes can only be shown to their owners." );
	}

	private function newCommand(Bike $bike): CreateRefuelingCommand {
		$command = new CreateRefuelingCommand ();
		$command->bike = $bike;
		$command->datetime = new \DateTime ( 'today' );
		$command->isTankFull = true;
		$command->isNotBreakingContinuum = true;
		$command->currency = $this->rates->likelyCurrency ( $this->getUser () );

		return $command;
	}

	/**
	 * The form on its page.
	 *
	 * @param Bike|null $shortcut the vehicle whose own form this is, for a shortcut on a phone
	 * @param array{stop: array<string, mixed>, problems: Problem[], photos: list<array{id: string, url: string}>, corrects?: bool, figures?: array<string, mixed>}|null $stop one that is corrected, to fill the form in with
	 * @param list<array{vehicle: string|null, name: string}> $last who was at the pump the last time, to begin with
	 */
	private function page(FormInterface $form, ?Bike $shortcut = null, ?array $stop = null, array $last = [ ]): Response {
		return $this->render ( 'dashboard/refueling/new.html.twig', [ 
				'form' => $form->createView (),
				'rates' => $this->rates->of ( $this->getUser () ),
				'shortcut' => $shortcut,
				'waiting' => $stop,
				'last' => $last
		] );
	}

	/**
	 *
	 * @param CreateRefuelingCommand $crc
	 * @param Request $request
	 * @param Bike|null $shortcut the vehicle whose own form this is, for a shortcut on a phone
	 * @param list<array{vehicle: string|null, name: string}> $last who was at the pump the last time
	 * @return Response
	 */
	private function compileForm(CreateRefuelingCommand $crc, Request $request, ManagerRegistry $doctrine, TranslatorInterface $translator, RefuelingChain $chain, ?Bike $shortcut = null, array $last = [ ]): Response {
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

		return $this->page ( $form, $shortcut, last: $last );
	}
}
