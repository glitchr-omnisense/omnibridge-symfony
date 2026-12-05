<?php

namespace Omnibridge\Symfony\Tests\Routing;

use Base\Routing\Matcher\AdvancedUrlMatcher;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Controller\RedirectController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * omnibase's matcher under Symfony answers a request whose address matches a route its method does not allow as
 * Symfony's own matcher does: MethodNotAllowedException with the allowed methods, which the router listener turns into
 * a 405 with `Allow`. It used to catch every exception of the matcher and retry the address with a trailing slash,
 * whose ResourceNotFoundException then made the answer a 404 (omnibridge/parity's former `method-not-allowed`).
 * match() on an address alone keeps answering "no route" for it: its callers (breadcrumbs, the localizer) ask whether
 * an address is a page, not what a request gets. A scheme a route refuses is redirected as with Symfony's own matcher:
 * at once by the router listener on Symfony 8.2 (symfony/routing's controller), by FrameworkBundle's controller before.
 * A route that redirects by its own defaults is matched alike on every Symfony.
 */
#[Group('without-omniauth')]
final class AdvancedUrlMatcherTest extends TestCase
{
    /** What Symfony 8.2's `redirect_to` writes into a route, with the address: symfony/routing's controller. */
    private const ROUTING_URL_REDIRECT = 'Symfony\Component\Routing\Controller\RedirectController::urlRedirectAction';

    /** @return array<mixed> */
    private function compiledRoutes(): array
    {
        $routes = new RouteCollection();
        $routes->add('home', new Route('/'));
        $routes->add('preview', new Route('/preview', methods: ['POST']));
        $routes->add('note', new Route('/notes/{slug}', methods: ['GET', 'HEAD']));
        $routes->add('note_edit', new Route('/notes/{slug}/edit', methods: ['PUT', 'PATCH']));
        $routes->add('folder', new Route('/folder/'));
        $routes->add('secure', new Route('/secure', schemes: ['https']));
        $routes->add('target', new Route('/target'));
        // `redirect_to: /target` and `redirect_to: https://example.com/elsewhere` on Symfony 8.2 (the same defaults
        // written by hand, so that every Symfony runs these cases).
        $routes->add('moved', new Route('/moved', ['_controller' => self::ROUTING_URL_REDIRECT, 'path' => '/target']));
        $routes->add('away', new Route('/away', ['_controller' => self::ROUTING_URL_REDIRECT, 'path' => 'https://example.com/elsewhere']));
        $routes->add('legacy', new Route('/legacy', ['_controller' => RedirectController::class.'::urlRedirectAction', 'path' => '/target']));

        return (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
    }

    private function matcher(string $method = 'GET'): AdvancedUrlMatcher
    {
        $previous = AdvancedUrlMatcher::$router;
        AdvancedUrlMatcher::$router = null;
        try {
            return new AdvancedUrlMatcher($this->compiledRoutes(), new RequestContext('', $method));
        } finally {
            AdvancedUrlMatcher::$router = $previous;
        }
    }

    public function testARequestWhoseMethodTheRouteRefusesIsMethodNotAllowed(): void
    {
        try {
            $this->matcher()->matchRequest(Request::create('/preview', 'GET'));
            self::fail('GET /preview matched a POST-only route');
        } catch (MethodNotAllowedException $e) {
            self::assertSame(['POST'], $e->getAllowedMethods());
        }
    }

    public function testADynamicRouteGivesItsAllowedMethodsToo(): void
    {
        try {
            $this->matcher()->matchRequest(Request::create('/notes/first/edit', 'POST'));
            self::fail('POST /notes/first/edit matched a PUT/PATCH-only route');
        } catch (MethodNotAllowedException $e) {
            self::assertSame(['PUT', 'PATCH'], $e->getAllowedMethods());
        }
    }

    public function testTheAllowedMethodStillMatches(): void
    {
        self::assertSame('preview', $this->matcher()->matchRequest(Request::create('/preview', 'POST'))['_route']);
        self::assertSame('note', $this->matcher()->matchRequest(Request::create('/notes/first', 'GET'))['_route']);
        self::assertSame('first', $this->matcher()->matchRequest(Request::create('/notes/first', 'HEAD'))['slug']);
    }

    public function testAnAddressNoRouteMatchesIsStillNotFound(): void
    {
        $this->expectException(ResourceNotFoundException::class);
        $this->matcher()->matchRequest(Request::create('/no-such-page', 'GET'));
    }

    public function testTheTrailingSlashRetryStillMatches(): void
    {
        self::assertSame('folder', $this->matcher()->matchRequest(Request::create('/folder', 'GET'))['_route']);
        self::assertSame('folder', $this->matcher()->match('/folder')['_route']);
    }

    public function testASchemeTheRouteRefusesIsRedirectedAsWithSymfonysOwnMatcher(): void
    {
        $request = Request::create('http://localhost/secure');
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        $matcher = $this->matcher();
        (new RouterListener($matcher, $requestStack, $matcher->getContext()))->onKernelRequest($event);

        if (class_exists('Symfony\Component\Routing\Controller\RedirectController')) {
            // Symfony 8.2: the router listener answers at once, as for its own matcher - only for symfony/routing's
            // controller (FrameworkBundle's and its service are deprecated).
            $response = $event->getResponse();
            self::assertInstanceOf(RedirectResponse::class, $response);
            self::assertSame([301, 'https://localhost/secure'], [$response->getStatusCode(), $response->getTargetUrl()]);
        } else {
            // Before: FrameworkBundle's controller answers, as with FrameworkBundle's matcher.
            self::assertFalse($event->hasResponse());
            self::assertSame(RedirectController::class.'::urlRedirectAction', $request->attributes->get('_controller'));
            self::assertSame(['https', '/secure'], [$request->attributes->get('scheme'), $request->attributes->get('path')]);
        }
    }

    public function testARouteNamingSymfonyRoutingsRedirectControllerRedirects(): void
    {
        // Symfony 8.2's `redirect_to`: handed on to that controller, which redirects, not matched at the address it
        // names (an address of another site matches no route here).
        $moved = $this->matcher()->matchRequest(Request::create('/moved'));
        self::assertSame(['moved', self::ROUTING_URL_REDIRECT, '/target'], [$moved['_route'], $moved['_controller'], $moved['path']]);

        $away = $this->matcher()->matchRequest(Request::create('/away'));
        self::assertSame(['away', self::ROUTING_URL_REDIRECT, 'https://example.com/elsewhere'], [$away['_route'], $away['_controller'], $away['path']]);
    }

    public function testARouteNamingFrameworkBundlesRedirectControllerIsFollowedAsBefore(): void
    {
        // The name the matcher's own trailing-slash redirections carry, followed within the matcher on every Symfony.
        self::assertSame('target', $this->matcher()->matchRequest(Request::create('/legacy'))['_route']);
    }

    public function testMatchingAnAddressAloneKeepsAnsweringNoRoute(): void
    {
        // A breadcrumb or the localizer asking, during a GET, about an address only POST reaches: no page there, as
        // before (their callers catch ResourceNotFoundException).
        $this->expectException(ResourceNotFoundException::class);
        $this->matcher('GET')->match('/preview');
    }

    public function testTheRequestIsForgottenAfterARefusal(): void
    {
        $matcher = $this->matcher();
        try {
            $matcher->matchRequest(Request::create('/preview', 'GET'));
        } catch (MethodNotAllowedException) {
        }

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/preview');
    }
}
