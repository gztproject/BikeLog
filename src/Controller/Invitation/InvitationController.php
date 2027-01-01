<?php

namespace App\Controller\Invitation;

use App\Entity\Invitation\Invitation;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use App\Invitation\Invitations;
use App\Notification\MailSetup;
use App\Repository\User\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Inviting somebody by email: a client to a workshop, by its owner, or a new
 * user to BikeLog, by an administrator.
 */
#[IsGranted('ROLE_USER')]
final class InvitationController extends AbstractController
{
    private const ID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

    /** The name of the token that protects everything that is done to an invitation. */
    public const TOKEN = 'email-invitation';

    public function __construct(
        private readonly Invitations $invitations,
        private readonly MailSetup $mailSetup,
        private readonly RateLimiterFactoryInterface $invitationLimiter,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * What is said afterwards does not depend on whether the client has an account already.
     */
    #[Route('/dashboard/workshop/{id<'.self::ID.'>}/invite', methods: ['POST'], name: 'workshop_invite')]
    public function client(Request $request, Workshop $workshop, ValidatorInterface $validator): Response
    {
        if (! $workshop->isOwnedBy($this->sender())) {
            throw $this->createNotFoundException('Only its owner invites to a workshop.');
        }
        $this->checkToken($request);

        $email = $this->address($request, $validator);
        if ($email !== null) {
            $this->send($request, $email, $workshop);
        }

        return $this->back($workshop);
    }

    #[Route('/admin/user/invite', methods: ['POST'], name: 'admin_user_invite')]
    #[IsGranted('ROLE_ADMIN')]
    public function newUser(Request $request, ValidatorInterface $validator, UserRepository $users): Response
    {
        $this->checkToken($request);

        $email = $this->address($request, $validator);
        $account = $email === null ? null : $users->withEmail($email);
        if ($account !== null) {
            $this->addFlash('warning', $this->translator->trans($account->isEnabled() ? 'flash.invitation.hasAccount' : 'flash.invitation.isDeleted', ['%username%' => $account->getUsername()]));
        } elseif ($email !== null) {
            $this->send($request, $email, null);
        }

        return $this->back(null);
    }

    #[Route('/dashboard/invitation/{id<'.self::ID.'>}/again', methods: ['POST'], name: 'invitation_again')]
    public function again(Request $request, Invitation $invitation): Response
    {
        $this->denyUnlessManages($invitation);
        $this->checkToken($request);
        $this->send($request, $invitation->getEmail(), $invitation->getWorkshop());

        return $this->back($invitation->getWorkshop());
    }

    #[Route('/dashboard/invitation/{id<'.self::ID.'>}/withdraw', methods: ['POST'], name: 'invitation_withdraw')]
    public function withdraw(Request $request, Invitation $invitation): Response
    {
        $this->denyUnlessManages($invitation);
        $this->checkToken($request);
        $this->invitations->withdraw($invitation);
        $this->addFlash('success', $this->translator->trans('flash.invitation.withdrawn', ['%address%' => $invitation->getEmail()]));

        return $this->back($invitation->getWorkshop());
    }

    private function send(Request $request, string $email, ?Workshop $workshop): void
    {
        // Without a mail server the page itself says that nothing can be sent.
        if (! $this->mailSetup->isConfigured()) {
            return;
        }

        $sender = $this->sender();
        if (! $sender->isAdmin() && ! $this->invitationLimiter->create((string) $sender->getId())->consume()->isAccepted()) {
            $this->addFlash('warning', 'flash.invitation.tooMany');

            return;
        }

        $failure = $this->invitations->send($sender, $email, $workshop, $request->getLocale());
        if ($failure === null) {
            $this->addFlash('success', $this->translator->trans('flash.invitation.sent', ['%address%' => $email]));

            return;
        }

        // The words of the mail server help whoever can change the settings; the others can only pass it on.
        $this->addFlash('danger', $this->translator->trans('flash.invitation.failed.'.$failure->reason).' '.($sender->isAdmin()
            ? $this->translator->trans('flash.notifications.test.detail', ['%detail%' => $failure->detail])
            : $this->translator->trans('flash.notifications.test.tellAdmin')));
    }

    private function address(Request $request, ValidatorInterface $validator): ?string
    {
        $email = trim((string) $request->request->get('email'));
        if (count($validator->validate($email, [new NotBlank(), new Email(), new Length(['max' => 255])])) > 0) {
            $this->addFlash('danger', 'flash.invitation.addressWrong');

            return null;
        }

        return $email;
    }

    private function back(?Workshop $workshop): Response
    {
        return $workshop === null
            ? $this->redirectToRoute('admin_user_index', ['_fragment' => 'invitation'])
            : $this->redirectToRoute('workshop_show', ['id' => $workshop->getId(), '_fragment' => 'invitation']);
    }

    private function denyUnlessManages(Invitation $invitation): void
    {
        if (! $invitation->isManagedBy($this->sender())) {
            throw $this->createNotFoundException('An invitation concerns only who sent it.');
        }
    }

    private function checkToken(Request $request): void
    {
        if (! $this->isCsrfTokenValid(self::TOKEN, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('The form has expired.');
        }
    }

    private function sender(): User
    {
        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
