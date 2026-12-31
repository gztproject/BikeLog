<?php

namespace App\Controller\Bike;

use App\Bike\VehicleColour;
use App\Bike\VehicleRemover;
use App\Entity\Bike\Bike;
use App\Entity\Bike\CreateBikeCommand;
use App\Entity\Bike\UpdateBikeCommand;
use App\Form\Bike\BikeType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\Routing\Attribute\Route;
use Doctrine\Persistence\ManagerRegistry;

class BikeCommandController extends AbstractController {
	private const ONE = '/dashboard/bike/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}';

	/** The name of the token that protects deleting a vehicle. */
	public const TOKEN = 'bike';

	#[Route('/dashboard/bike/new', methods: ['GET', 'POST'], name: 'bike_new')]
    public function new(Request $request, ManagerRegistry $doctrine): Response {
		$cbc = new CreateBikeCommand ();
		$cbc->owner = $this->getUser ();
		$cbc->colour = VehicleColour::next ( $this->getUser ()->getBikes () );
		$form = $this->createForm ( BikeType::class, $cbc );

		$form->handleRequest ( $request );

		if ($form->isSubmitted () && $form->isValid ()) {
			$cbc->pictureFilename = $this->storePicture ( $form );

			$bike = $this->getUser ()->createBike ( $cbc );

			$em = $doctrine->getManager ();

			$em->persist ( $bike );
			$em->flush ();

			$this->addFlash ( 'success', 'flash.bike.saved' );

			return $this->redirectToRoute ( 'bike_show', array (
					'id' => $bike->getId ()
			) );
		}

		return $this->render ( 'dashboard/bike/new.html.twig', [ 
				'form' => $form->createView ()
		] );
	}

	/**
	 * Corrects what was entered for a vehicle. A picture is replaced only when a new one is sent.
	 */
	#[Route(self::ONE . '/edit', methods: ['GET', 'POST'], name: 'bike_edit')]
	public function edit(Request $request, Bike $bike, ManagerRegistry $doctrine, VehicleRemover $remover): Response {
		$this->denyUnlessOwner ( $bike );

		$command = UpdateBikeCommand::from ( $bike );
		$form = $this->createForm ( BikeType::class, $command );
		$form->handleRequest ( $request );

		if ($form->isSubmitted () && $form->isValid ()) {
			$replaced = $bike->getOwnPictureFilename ();
			$command->pictureFilename = $this->storePicture ( $form );

			$bike->update ( $command, $this->getUser () );
			$doctrine->getManager ()->flush ();

			if ($command->pictureFilename !== null && $bike->getOwnPictureFilename () !== $replaced) {
				$remover->removePicture ( $replaced );
			}
			$this->addFlash ( 'success', 'flash.bike.updated' );

			return $this->redirectToRoute ( 'bike_details', [ 
					'id' => $bike->getId ()
			] );
		}

		return $this->render ( 'dashboard/bike/edit.html.twig', [ 
				'form' => $form->createView (),
				'bike' => $bike
		] );
	}

	/**
	 * Says what goes with the vehicle, and deletes it once that is confirmed.
	 */
	#[Route(self::ONE . '/delete', methods: ['GET', 'POST'], name: 'bike_delete')]
	public function delete(Request $request, Bike $bike, VehicleRemover $remover): Response {
		$this->denyUnlessOwner ( $bike );

		if ($request->isMethod ( 'POST' )) {
			if (! $this->isCsrfTokenValid ( self::TOKEN, ( string ) $request->request->get ( '_token' ) )) {
				throw $this->createAccessDeniedException ( 'The form has expired.' );
			}

			$remover->remove ( $bike );
			$this->addFlash ( 'success', 'flash.bike.deleted' );

			return $this->redirectToRoute ( 'bike_index' );
		}

		return $this->render ( 'dashboard/bike/delete.html.twig', [ 
				'bike' => $bike,
				'counts' => $remover->count ( $bike ),
				'token' => self::TOKEN
		] );
	}

	private function denyUnlessOwner(Bike $bike): void {
		if ($bike->getOwner () != $this->getUser ())
			throw $this->createAccessDeniedException ( "Bikes can only be shown to their owners." );
	}

	/**
	 * Keeps the picture that was sent with the form, if one was.
	 *
	 * @return string|null the name it was stored under
	 */
	private function storePicture(FormInterface $form): ?string {
		$pictureFile = $form ['picture']->getData ();
		if (! $pictureFile) {
			return null;
		}

		$originalFilename = pathinfo ( $pictureFile->getClientOriginalName (), PATHINFO_FILENAME );
		// this is needed to safely include the file name as part of the URL
		$safeFilename = transliterator_transliterate ( 'Any-Latin; Latin-ASCII; [^A-Za-z0-9_] remove; Lower()', $originalFilename );
		$newFilename = $safeFilename . '-' . uniqid () . '.' . $pictureFile->guessExtension ();

		try {
			$pictureFile->move ( $this->getParameter ( 'bike_pictures_directory' ), $newFilename );
		} catch ( FileException $e ) {
			// The vehicle is saved without the picture.
			return null;
		}

		return $newFilename;
	}
}
