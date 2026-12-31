<?php

namespace App\Controller\User;

use App\Entity\User\User;
use App\Form\User\EmailSettingsType;
use App\Notification\MailSetup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Where a user chooses which emails to get.
 */
class EmailSettingsController extends AbstractController
{
    #[Route('/dashboard/notifications', methods: ['GET', 'POST'], name: 'user_notifications')]
    #[IsGranted('ROLE_USER')]
    public function edit(Request $request, EntityManagerInterface $entityManager, MailSetup $mailSetup): Response
    {
        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $form = $this->createForm(EmailSettingsType::class, [
            'emailReminders' => $user->wantsEmailReminders(),
            'emailMonthlyOverview' => $user->wantsMonthlyOverview(),
            'emailYearlyOverview' => $user->wantsYearlyOverview(),
            // Until a language is chosen, offer the one the user is reading now.
            'locale' => $user->getLocale() ?? (in_array($request->getLocale(), User::LOCALES, true) ? $request->getLocale() : User::LOCALES[0]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $user->changeEmailSettings(
                (bool) $data['emailReminders'],
                (bool) $data['emailMonthlyOverview'],
                (bool) $data['emailYearlyOverview'],
                $data['locale'],
                $user
            );
            $entityManager->flush();
            $this->addFlash('success', 'flash.notifications.saved');

            return $this->redirectToRoute('user_notifications');
        }

        return $this->render('dashboard/user/notifications.html.twig', [
            'form' => $form,
            'mailConfigured' => $mailSetup->isConfigured(),
        ]);
    }
}
