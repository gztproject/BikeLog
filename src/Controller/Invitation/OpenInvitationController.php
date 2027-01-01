<?php

namespace App\Controller\Invitation;

use App\Controller\Workshop\SharingController;
use App\Entity\Invitation\Invitation;
use App\Entity\User\User;
use App\EventSubscriber\LocaleSubscriber;
use App\Form\Invitation\NewAccountType;
use App\Invitation\Invitations;
use App\Invitation\NewAccount;
use App\Repository\User\UserRepository;
use App\Repository\Workshop\VehicleShareRepository;
use App\Workshop\SharedBook;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Where the link of an invitation leads. Opening it uses nothing up: mail
 * programs and virus scanners open links as well. Whoever has an account
 * signs in, and somebody new makes one here.
 */
final class OpenInvitationController extends AbstractController
{
    use TargetPathTrait;

    private const FIREWALL = 'main';

    public function __construct(private readonly Invitations $invitations)
    {
    }

    #[Route('/invitation/{code<[a-f0-9]{64}>}', methods: ['GET', 'POST'], name: 'invitation')]
    public function open(Request $request, string $code, UserRepository $users, VehicleShareRepository $shares, SharedBook $book, Security $security, TranslatorInterface $translator): Response
    {
        $invitation = $this->invitations->open($code);
        if ($invitation === null) {
            return $this->gone();
        }

        $user = $this->getUser();
        $response = $user instanceof User
            ? $this->forRider($request, $invitation, $code, $user, $shares, $book)
            : $this->forVisitor($request, $invitation, $code, $users, $security, $translator);
        // The address of this page is as good as a key, so it is not passed on to other sites.
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    /**
     * A client who has an account chooses the vehicles, as with the link the workshop gives out itself.
     */
    private function forRider(Request $request, Invitation $invitation, string $code, User $rider, VehicleShareRepository $shares, SharedBook $book): Response
    {
        $workshop = $invitation->getWorkshop();
        if ($workshop === null) {
            $this->addFlash('info', 'flash.invitation.signedIn');

            return $this->redirectToRoute('dashboard_index');
        }
        if ($workshop->isOwnedBy($rider)) {
            $this->addFlash('info', 'flash.invitation.ownWorkshop');

            return $this->redirectToRoute('workshop_show', ['id' => $workshop->getId()]);
        }

        if ($request->isMethod('POST')) {
            if (! $this->isCsrfTokenValid(InvitationController::TOKEN, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('The form has expired.');
            }
            $chosen = array_values(array_filter($request->request->all('vehicles'), is_string(...)));
            $book->share($rider, $workshop, $chosen);
            $this->invitations->withdraw($invitation);
            $this->addFlash('success', $chosen === [] ? 'flash.workshop.sharedNone' : 'flash.workshop.shared');

            return $this->redirectToRoute('workshop_show', ['id' => $workshop->getId()]);
        }

        return $this->render('dashboard/workshop/join.html.twig', [
            'workshop' => $workshop,
            'bikes' => $rider->getBikes(),
            'shared' => SharingController::ids($shares->ofRider($rider, $workshop)),
            'action' => $this->generateUrl('invitation', ['code' => $code]),
            'token' => InvitationController::TOKEN,
        ]);
    }

    private function forVisitor(Request $request, Invitation $invitation, string $code, UserRepository $users, Security $security, TranslatorInterface $translator): Response
    {
        $page = $this->generateUrl('invitation', ['code' => $code]);
        // Until they chose a language here, the page is in that of the email.
        if ($request->isMethod('GET') && ! $request->cookies->has(LocaleSubscriber::COOKIE) && $request->getLocale() !== $invitation->getLocale()) {
            return $this->redirectToRoute('invitation', ['code' => $code, '_locale' => $invitation->getLocale()]);
        }
        // After signing in, even at the second try, the way leads back here.
        $this->saveTargetPath($request->getSession(), self::FIREWALL, $page);

        $known = $users->withEmail($invitation->getEmail());
        if ($known !== null) {
            return $this->render('invitation/open.html.twig', ['invitation' => $invitation, 'known' => $known, 'form' => null]);
        }

        $account = new NewAccount();
        $form = $this->createForm(NewAccountType::class, $account, ['action' => $page]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $users->isUsernameTaken((string) $account->username)) {
            $form->get('username')->addError(new FormError($translator->trans('account.username_taken', [], 'validators')));
        }
        if (! $form->isSubmitted() || ! $form->isValid()) {
            return $this->render('invitation/open.html.twig', ['invitation' => $invitation, 'known' => null, 'form' => $form]);
        }

        $workshop = $invitation->getWorkshop();
        try {
            $user = $this->invitations->createAccount($invitation, $account);
        } catch (UniqueConstraintViolationException) {
            // Somebody took the name in this very moment.
            $this->addFlash('danger', 'flash.user.usernameTaken');

            return $this->redirect($page);
        }
        if ($user === null) {
            return $this->gone();
        }

        $this->removeTargetPath($request->getSession(), self::FIREWALL);
        $security->login($user, 'form_login', self::FIREWALL);
        $this->addFlash('success', $workshop === null ? 'flash.invitation.accountMade' : 'flash.invitation.clientMade');

        return $workshop === null
            ? $this->redirectToRoute('dashboard_index')
            : $this->redirectToRoute('workshop_show', ['id' => $workshop->getId()]);
    }

    /**
     * The same for a link that is too old, used, withdrawn or made up.
     */
    private function gone(): Response
    {
        return $this->render('invitation/gone.html.twig', [], new Response(status: Response::HTTP_GONE));
    }
}
