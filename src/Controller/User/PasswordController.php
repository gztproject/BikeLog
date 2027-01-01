<?php

namespace App\Controller\User;

use App\Entity\User\User;
use App\EventSubscriber\LocaleSubscriber;
use App\Form\Type\NewPasswordType;
use App\Notification\MailAttempt;
use App\Notification\MailSetup;
use App\Password\ForgottenPasswords;
use App\Password\PasswordLink;
use App\Password\PasswordLinks;
use App\Password\PasswordMailer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A new password for somebody who does not know the old one. Everybody
 * chooses their own: an administrator can only have the link sent, or pass it
 * on, and never gets to know a password.
 */
final class PasswordController extends AbstractController
{
    private const ID = '[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}';

    /** The name of the token that protects making a link for somebody. */
    public const TOKEN = 'password-link';

    #[Route('/password/forgotten', methods: ['GET', 'POST'], name: 'password_forgotten')]
    public function forgotten(Request $request, ForgottenPasswords $forgotten, RateLimiterFactoryInterface $passwordAddressLimiter, TranslatorInterface $translator): Response
    {
        if (! $forgotten->canBeAnswered()) {
            return $this->render('password/forgotten.html.twig', ['form' => null]);
        }

        $form = $this->createFormBuilder()
            ->add('who', TextType::class, [
                'label' => 'label.usernameOrEmail',
                'attr' => ['maxlength' => 255, 'autocomplete' => 'username', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'autofocus' => true],
                'constraints' => [
                    new NotBlank(message: 'account.who_required', normalizer: 'trim'),
                    new Length(max: 255, maxMessage: 'account.too_long'),
                ],
            ])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($passwordAddressLimiter->create((string) $request->getClientIp())->consume()->isAccepted()) {
                $forgotten->ask(trim((string) $form->get('who')->getData()), $request->getLocale());

                return $this->redirectToRoute('password_asked');
            }
            $form->get('who')->addError(new FormError($translator->trans('account.too_many_requests', [], 'validators')));
        }

        return $this->render('password/forgotten.html.twig', ['form' => $form]);
    }

    /**
     * The same for everybody, whether there is such an account or not.
     */
    #[Route('/password/sent', methods: ['GET'], name: 'password_asked')]
    public function asked(): Response
    {
        return $this->render('password/asked.html.twig');
    }

    /**
     * Where the link leads. Opening it uses nothing up: mail programs and virus scanners open links as well.
     */
    #[Route('/password/{id<'.self::ID.'>}/{until<\d{1,10}>}/{signature<[a-f0-9]{64}>}', methods: ['GET', 'POST'], name: 'password_choose')]
    public function choose(Request $request, string $id, int $until, string $signature, PasswordLinks $links, UserPasswordHasherInterface $passwordHasher, EntityManagerInterface $entityManager, Security $security): Response
    {
        $user = $links->open($id, $until, $signature);
        if ($user === null) {
            return $this->private($this->render('password/gone.html.twig', [], new Response(status: Response::HTTP_GONE)));
        }

        // Until they chose a language here, the page is in that of the email.
        $language = $request->query->all()['language'] ?? null;
        if ($request->isMethod('GET') && is_string($language) && $language !== $request->getLocale() && ! $request->cookies->has(LocaleSubscriber::COOKIE)) {
            return $this->private($this->redirectToRoute('password_choose', ['id' => $id, 'until' => $until, 'signature' => $signature, '_locale' => $language]));
        }

        $form = $this->createFormBuilder()->add('password', NewPasswordType::class)->getForm();
        $form->handleRequest($request);
        if (! $form->isSubmitted() || ! $form->isValid()) {
            return $this->private($this->render('password/choose.html.twig', ['form' => $form, 'user' => $user]));
        }

        $user->choosePassword((string) $form->get('password')->getData(), $passwordHasher);
        $entityManager->flush();
        // Straight in: after trying the old password a few times, the sign-in page would make them wait.
        $security->login($user, 'form_login', 'main');
        $this->addFlash('success', 'flash.password.changed');

        return $this->redirectToRoute('dashboard_index');
    }

    /**
     * An administrator has a link sent to a user, or gets it to pass it on.
     */
    #[Route('/admin/user/{id<'.self::ID.'>}/password', methods: ['POST'], name: 'admin_user_password')]
    #[IsGranted('ROLE_ADMIN')]
    public function forUser(Request $request, User $user, PasswordLinks $links, PasswordMailer $mailer, MailAttempt $attempt, MailSetup $mailSetup, TranslatorInterface $translator, LoggerInterface $logger, ForgottenPasswords $forgotten): Response
    {
        $admin = $this->getUser();
        // Their own password administrators change as everybody does, with the old one.
        if (! $admin instanceof User || $admin->getId()->equals($user->getId()) || ! $user->isEnabled()) {
            throw $this->createNotFoundException('There is nobody here to make a link for.');
        }
        if (! $this->isCsrfTokenValid(self::TOKEN, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('The form has expired.');
        }

        $language = $user->getLocale() ?? $request->getLocale();
        $link = $links->make($user, PasswordLink::A_DAY, $language);
        $isSent = $request->request->has('send') && $mailSetup->isConfigured();
        $logger->notice('An administrator made a link to choose a new password.', ['administrator' => $admin->getUsername(), 'user' => $user->getUsername(), 'sent' => $isSent]);
        if (! $isSent) {
            return $this->private($this->render('admin/user/show.html.twig', ['user' => $user, 'passwordLink' => $link->url, 'mailConfigured' => $mailSetup->isConfigured(), 'formWorks' => $forgotten->canBeAnswered()]));
        }

        $failure = $attempt->make(
            fn () => $mailer->send((string) $user->getEmail(), [$link], $language, $admin),
            'The link to choose a new password could not be sent.'
        );
        if ($failure === null) {
            $this->addFlash('success', $translator->trans('flash.password.sent', ['%address%' => $user->getEmail()]));
        } else {
            $this->addFlash('danger', $translator->trans('flash.password.notSent', ['%detail%' => $failure->detail]));
        }

        return $this->redirectToRoute('admin_user_show', ['id' => $user->getId()]);
    }

    /**
     * The address of the page, or what is on it, is as good as a key. It is not kept and not passed on to other sites.
     */
    private function private(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
