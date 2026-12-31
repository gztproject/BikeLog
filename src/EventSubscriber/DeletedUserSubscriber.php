<?php

namespace App\EventSubscriber;

use App\Entity\User\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Ends the session of an account that was deleted while it was signed in.
 *
 * The user is read from the database again on every request, so the next
 * thing a deleted user opens signs them out.
 */
final class DeletedUserSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After the firewall (priority 8), which is what loads the user.
        return [KernelEvents::REQUEST => ['onRequest', 0]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (! $event->isMainRequest()) {
            return;
        }

        $user = $this->security->getUser();
        if (! $user instanceof User || $user->isEnabled()) {
            return;
        }

        $event->setResponse($this->security->logout(false) ?? new RedirectResponse($this->urls->generate('app_login')));
    }
}
