<?php

namespace App\Controller\User;

use App\Entity\User\User;
use App\Phone\ShortcutVehicles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * How to put BikeLog and the refuelling of each vehicle on a phone.
 */
class PhoneController extends AbstractController
{
    #[Route('/dashboard/phone', methods: ['GET'], name: 'user_phone')]
    #[IsGranted('ROLE_USER')]
    public function show(ShortcutVehicles $vehicles): Response
    {
        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $this->render('dashboard/user/phone.html.twig', [
            'bikes' => $vehicles->of($user),
            'shownOnAndroid' => ShortcutVehicles::SHOWN_ON_ANDROID,
        ]);
    }
}
