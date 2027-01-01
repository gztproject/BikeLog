<?php

namespace App\Controller;

use App\Entity\Bike\Bike;
use App\Entity\User\User;
use App\Phone\AppManifest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The files that make BikeLog an app on a phone. They name the vehicles of
 * whoever is signed in, so the pages ask for them with the cookies.
 *
 * They are not under /dashboard: signed out, that would answer with the
 * sign-in page and lead here after signing in.
 */
class AppManifestController extends AbstractController
{
    #[Route('/manifest', methods: ['GET'], name: 'app_manifest')]
    public function app(AppManifest $manifest): JsonResponse
    {
        $user = $this->getUser();

        return $this->manifest($manifest->forApp($user instanceof User ? $user : null));
    }

    #[Route('/manifest/refueling/{id<[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}>}', methods: ['GET'], name: 'refueling_manifest')]
    public function refuelling(Bike $bike, AppManifest $manifest): JsonResponse
    {
        $user = $this->getUser();
        if (! $user instanceof User || ! $bike->getOwner()->getId()->equals($user->getId())) {
            throw $this->createNotFoundException();
        }

        return $this->manifest($manifest->forRefuelling($bike));
    }

    private function manifest(array $content): JsonResponse
    {
        $response = new JsonResponse($content, headers: ['Content-Type' => 'application/manifest+json']);
        $response->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');

        return $response;
    }
}
