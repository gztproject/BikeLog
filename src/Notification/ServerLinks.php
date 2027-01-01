<?php

namespace App\Notification;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * Links for emails that are sent while somebody has a page open.
 *
 * They start with the address this server is set up with (DEFAULT_URI), when
 * there is one. The address in the browser is only what the request says it
 * is, and the reader has to be able to trust the link.
 */
final class ServerLinks
{
    private const HERE = 'localhost';

    public function __construct(
        private readonly RouterInterface $router,
        #[Autowire('%env(DEFAULT_URI)%')] private readonly string $serverAddress,
    ) {
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function to(string $route, array $parameters = []): string
    {
        $current = $this->router->getContext();
        $own = RequestContext::fromUri($this->serverAddress);
        try {
            if ($own->getHost() !== self::HERE) {
                $this->router->setContext($own);
            }

            return $this->router->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        } finally {
            $this->router->setContext($current);
        }
    }

    /**
     * Whether nobody but the server decides where the links lead. Without an
     * address of its own that is so only on the computer it runs on. Anywhere
     * else a stranger could have a link sent to somebody that leads to them.
     */
    public function areSafeForStrangers(): bool
    {
        return RequestContext::fromUri($this->serverAddress)->getHost() !== self::HERE || $this->router->getContext()->getHost() === self::HERE;
    }
}
