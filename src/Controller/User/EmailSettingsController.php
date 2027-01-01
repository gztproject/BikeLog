<?php

namespace App\Controller\User;

use App\Entity\User\User;
use App\Form\User\EmailSettingsType;
use App\Notification\MailSetup;
use App\Notification\TestEmail;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Where a user chooses which emails to get.
 */
class EmailSettingsController extends AbstractController
{
    private const TEST_TOKEN = 'email-test';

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
            'testToken' => self::TEST_TOKEN,
        ]);
    }

    /**
     * Sends one message to the address of who asks, and to no other.
     */
    #[Route('/dashboard/notifications/test', methods: ['POST'], name: 'user_notifications_test')]
    #[IsGranted('ROLE_USER')]
    public function test(Request $request, MailSetup $mailSetup, TestEmail $testEmail, RateLimiterFactoryInterface $emailTestLimiter, TranslatorInterface $translator): Response
    {
        $user = $this->getUser();
        if (! $user instanceof User || ! $this->isCsrfTokenValid(self::TEST_TOKEN, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        // Without a mail server the page itself says that nothing is sent.
        if ($mailSetup->isConfigured()) {
            $this->addFlash(...$this->sendTest($user, $testEmail, $emailTestLimiter, $translator));
        }

        return $this->redirectToRoute('user_notifications');
    }

    /**
     * @return array{string, string} the kind of message and what it says
     */
    private function sendTest(User $user, TestEmail $testEmail, RateLimiterFactoryInterface $limiter, TranslatorInterface $translator): array
    {
        $limit = $limiter->create((string) $user->getId())->consume();
        if (! $limit->isAccepted()) {
            $minutes = max(1, (int) round(($limit->getRetryAfter()->getTimestamp() - time()) / 60));

            return ['warning', $translator->trans('flash.notifications.test.tooMany', ['%minutes%' => $minutes])];
        }

        $failure = $testEmail->sendTo($user);
        if ($failure === null) {
            return ['success', $translator->trans('flash.notifications.test.accepted', ['%address%' => $user->getEmail()])];
        }

        // The words of the mail server help whoever can change the settings; the others can only pass it on.
        return ['danger', $translator->trans('flash.notifications.test.'.$failure->reason).' '.($this->isGranted('ROLE_ADMIN')
            ? $translator->trans('flash.notifications.test.detail', ['%detail%' => $failure->detail])
            : $translator->trans('flash.notifications.test.tellAdmin'))];
    }
}
