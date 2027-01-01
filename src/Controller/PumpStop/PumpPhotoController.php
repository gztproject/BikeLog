<?php

namespace App\Controller\PumpStop;

use App\Entity\PumpStop\PumpPhoto;
use App\Entity\PumpStop\PumpStop;
use App\PumpStop\PumpPhotoStore;
use App\Repository\PumpStop\PumpStopRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The photos of a stop at a pump. Only the one who took them gets to them; to
 * anyone else they do not exist.
 */
final class PumpPhotoController extends AbstractController
{
    private const UUID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

    /** The name of the token that protects deleting the photos that were kept. */
    public const TOKEN = 'pump-photos';

    /**
     * Takes one photo, as it is. The phone sends it after the stop itself
     * (public/outbox.js), and again when the answer got lost.
     *
     * The same as with the stop there is no token: another site can only make
     * a browser send a picture as such when this one allows it.
     */
    #[Route('/dashboard/pump-stops/{id<'.self::UUID.'>}/photos/{photo<'.self::UUID.'>}', methods: ['POST'], name: 'pump_photo_send')]
    public function send(Request $request, string $id, string $photo, PumpStopRepository $stops, PumpPhotoStore $store, EntityManagerInterface $entityManager): JsonResponse
    {
        if (! str_starts_with((string) $request->headers->get('Content-Type'), 'image/')) {
            return new JsonResponse(['state' => 'unreadable'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }
        $stop = $stops->find(strtolower($id));
        // The figures were entered meanwhile, or the stop was discarded: nobody needs the photo any more.
        if ($stop === null || ! $stop->isOf($this->getUser()) || ! ($stop->isWaiting() || $stop->keepsPhotos())) {
            return new JsonResponse(['state' => 'notWanted'], Response::HTTP_NOT_FOUND);
        }
        $known = $entityManager->find(PumpPhoto::class, strtolower($photo));
        if ($known !== null) {
            return new JsonResponse(['state' => $known->getStop() === $stop ? 'kept' : 'notWanted']);
        }
        if ($stop->getPhotos()->count() >= PumpPhotoStore::MAX_PHOTOS) {
            return new JsonResponse(['state' => 'notWanted'], Response::HTTP_CONFLICT);
        }

        $content = $request->getContent();
        $type = strlen($content) > PumpPhotoStore::MAX_SIZE ? null : PumpPhotoStore::typeOf($content);
        if ($type === null) {
            return new JsonResponse(['state' => 'unreadable'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        $taken = $stop->addPhoto(strtolower($photo), $type, $this->getUser());
        try {
            $store->keep($taken, $content);
            $entityManager->flush();
        } catch (FileException|UniqueConstraintViolationException) {
            // A full disk, or sent twice at the same moment. It is sent again.
            return new JsonResponse(['state' => 'again'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return new JsonResponse(['state' => 'kept']);
    }

    #[Route('/dashboard/pump-photos/{id<'.self::UUID.'>}', methods: ['GET'], name: 'pump_photo_show')]
    public function show(PumpPhoto $photo, PumpPhotoStore $store): Response
    {
        if (! $photo->getStop()->isOf($this->getUser()) || ! is_file($store->path($photo))) {
            throw $this->createNotFoundException('There is no such photo for this user.');
        }

        $response = new BinaryFileResponse($store->path($photo), 200, [
            'Content-Type' => $photo->getType(),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $photo->getFilename());
        $response->headers->set('Cache-Control', 'private, max-age=86400');

        return $response;
    }

    /**
     * Deletes the photos that were kept with a refuelling.
     */
    #[Route('/dashboard/pump-stops/{id<'.self::UUID.'>}/photos/delete', methods: ['POST'], name: 'pump_photo_delete')]
    public function delete(Request $request, PumpStop $stop, PumpPhotoStore $store, EntityManagerInterface $entityManager): Response
    {
        if (! $stop->isOf($this->getUser())) {
            throw $this->createNotFoundException('There is no such stop for this user.');
        }
        if (! $this->isCsrfTokenValid(self::TOKEN, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('The form has expired.');
        }

        if (! $stop->isWaiting()) {
            $photos = $stop->leavePhotos();
            $entityManager->flush();
            // The files go last: a photo that is still recorded always has one.
            $store->discard($photos);
            $this->addFlash('success', 'flash.refueling.photosDeleted');
        }
        foreach ($stop->getOwnTurns() as $turn) {
            if ($turn->getRefueling() !== null) {
                return $this->redirectToRoute('refueling_edit', ['id' => $turn->getRefueling()->getId()]);
            }
        }

        return $this->redirectToRoute('refueling_index');
    }
}
