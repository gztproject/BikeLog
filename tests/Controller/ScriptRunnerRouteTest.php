<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * A proof-of-concept page used to start a shell script from the web server's
 * directory for any signed-in rider. No page may be registered at that address.
 */
class ScriptRunnerRouteTest extends KernelTestCase
{
    public function testNoRouteIsRegisteredAtTheProofOfConceptAddress(): void
    {
        $router = static::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        foreach ($router->getRouteCollection() as $name => $route) {
            self::assertStringNotContainsStringIgnoringCase('poc', $name);
            self::assertDoesNotMatchRegularExpression('#/poc(/|$)#i', $route->getPath(), sprintf('Route "%s" serves the proof-of-concept address.', $name));
        }
    }
}
