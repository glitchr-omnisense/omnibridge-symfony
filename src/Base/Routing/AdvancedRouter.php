<?php

namespace Base\Routing;

use Base\Routing\CookieDomain;
use Symfony\Contracts\Service\ResetInterface;
use Base\Routing\Generator\AdvancedUrlGenerator;
use Base\Routing\Matcher\AdvancedUrlMatcher;
use Base\Service\LocalizerInterface;
use Base\Service\ParameterBagInterface;
use InvalidArgumentException;
use LogicException;
use Psr\Cache\CacheItemInterface;
use Symfony\Bridge\Twig\Extension\AssetExtension;
use Symfony\Bundle\FrameworkBundle\Routing\Router;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\KernelEvent;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Security\Http\FirewallMapInterface;
use Symfony\Contracts\Cache\CacheInterface;

use Symfony\Contracts\EventDispatcher\Event;

class AdvancedRouter implements AdvancedRouterInterface, ResetInterface
{
    /**
     * @var Router
     */
    protected Router $router;

    /**
     * @var RequestStack
     */
    protected RequestStack $requestStack;

    /**
     * @var ParameterBagInterface
     */
    protected ParameterBagInterface $parameterBag;

    /**
     * @var LocalizerInterface
     */
    protected LocalizerInterface $localizer;

    /**
     * @var AssetExtension
     */
    protected AssetExtension $assetTwigExtension;

    /**
     * @var CacheInterface
     */
    protected CacheInterface $cache;
    protected ?CacheItemInterface $cacheRoutes = null;

    protected FirewallMapInterface $firewallMap;

    protected string $environment;

    protected bool $debug;
    protected ?string $cacheName;

    protected bool $useAdvancedFeatures;
    protected bool $useFallbacks;

    public function getLocaleLang(?string $lang = null): string
    {
        return $this->localizer->getLocaleLang($lang);
    }

    public function getLocale(?string $locale = null): string
    {
        return $this->localizer->getLocale($locale);
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    /** base.router.fallback_locale: the language a name declared per language is read in last (null: none). */
    private ?string $fallbackLocale = null;

    /** @internal the generator's: base.router.fallback_locale */
    public function getFallbackLocale(): ?string
    {
        return $this->fallbackLocale;
    }

    public function __construct(Router $router, RequestStack $requestStack, FirewallMapInterface $firewallMap, ParameterBagInterface $parameterBag, LocalizerInterface $localizer, AssetExtension $assetTwigExtension, CacheInterface $cache, string $debug, string $environment)
    {
        $this->debug = $debug;
        $this->environment = $environment;

        $this->router = $router;
        $this->requestStack = $requestStack;
        $this->parameterBag = $parameterBag;
        $this->localizer = $localizer;
        $this->assetTwigExtension = $assetTwigExtension;
        $this->firewallMap = $firewallMap;

        $this->cache = $cache;
        $this->cacheName = "router." . hash('md5', self::class);

        $this->useAdvancedFeatures = $parameterBag->get("base.router.use_custom") ?? false;
        $this->useFallbacks = $parameterBag->get("base.router.use_fallbacks") ?? false;
        $fallbackLocale = $parameterBag->get("base.router.fallback_locale");
        $this->fallbackLocale = \is_string($fallbackLocale) && '' !== $fallbackLocale ? $fallbackLocale : null;

        // The router's options name the matcher and the generator from the container's compilation (AdvancedRouterPass);
        // set here as well for a router this one is given by hand.
        AdvancedUrlMatcher::$router = $this;
        $this->router->setOption("matcher_class", AdvancedUrlMatcher::class);
        AdvancedUrlGenerator::$router = $this;
        $this->router->setOption("generator_class", AdvancedUrlGenerator::class);
    }

    /** The container of the kernel booted last (BaseBundle::boot()), where the matcher and the generator find this router. */
    private static ?ContainerInterface $container = null;

    /**
     * The booted kernel's container: the matcher and the generator its router's options name (AdvancedRouterPass) make
     * this router from it when they first need it (current()), so a kernel's boot no longer makes it - with Symfony's
     * router, the localizer, the firewall map and the cache it is given - for a command or a request that matches and
     * generates nothing. The router this container made already is theirs at once; a previous kernel's is forgotten.
     */
    public static function setContainer(ContainerInterface $container): void
    {
        self::$container = $container;
        AdvancedUrlMatcher::$router = AdvancedUrlGenerator::$router = $container->initialized('advanced_router') ? $container->get('advanced_router') : null;
    }

    /**
     * A kernel's container let go of at its shutdown, if it is still the one handed: the router it made stays the
     * matcher's and the generator's (a router kept past the kernel generates as before), none is made from it any more.
     */
    public static function forgetContainer(ContainerInterface $container): void
    {
        if (self::$container === $container) {
            self::$container = null;
        }
    }

    /** This router as the booted kernel's container makes it; null where no container was handed, or it has none. */
    public static function current(): ?AdvancedRouterInterface
    {
        return self::$container?->has('advanced_router') ? self::$container->get('advanced_router') : null;
    }

    public function useAdvancedFeatures(): bool
    {
        return $this->useAdvancedFeatures;
    }

    public function useFallbacks(): bool
    {
        return $this->useFallbacks;
    }

    public function getCache(): CacheInterface
    {
        return $this->cache;
    }

    public function getCacheName(): string
    {
        return $this->cacheName;
    }

    /**
     * @return mixed|CacheItemInterface
     */
    public function getCacheRoutes()
    {
        // Read when asked: the constructor read it, and two items nothing used (route_matches, route_groups), from
        // the cache pool on every request, for a list the generator no longer writes there.
        return $this->cacheRoutes ??= $this->cache->getItem($this->cacheName . ".routes");
    }

    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        if (getenv("SHELL_VERBOSITY") > 0 && php_sapi_name() == "cli") {
            echo " // Warming up cache... Advanced router" . PHP_EOL . PHP_EOL;
        }

        return $this->router->warmUp($cacheDir, $buildDir);
    }

    public function isCli(): bool
    {
        return is_cli();
    }

    public function isDebug(): bool
    {
        return $this->debug;
    }

    public function isProfiler(mixed $request = null): bool
    {
        if (!$request) {
            $request = $this->requestStack->getCurrentRequest();
        }

        if ($request instanceof KernelEvent) {
            $request = $request->getRequest();
        } elseif ($request instanceof RequestStack) {
            $request = $request->getCurrentRequest();
        }

        $route = $this->getRouteName();
        if (!$route) {
            return false;
        }

        return str_starts_with($route, "_wdt") || str_starts_with($route, "_profiler");
    }

    public function isUX(mixed $request = null): bool
    {
        if (!$request) {
            $request = $this->requestStack->getCurrentRequest();
        }
        if ($request instanceof KernelEvent) {
            $request = $request->getRequest();
        } elseif ($request instanceof RequestStack) {
            $request = $request->getCurrentRequest();
        } elseif (!$request instanceof Request) {
            return false;
        }

        $route = $this->getRouteName();
        if (!$route) {
            return false;
        }

        return str_starts_with($route, "ux_");
    }

    public function isAPI(mixed $request = null): bool
    {
        if (!$request) {
            $request = $this->requestStack->getCurrentRequest();
        }
        if ($request instanceof KernelEvent) {
            $request = $request->getRequest();
        } elseif ($request instanceof RequestStack) {
            $request = $request->getCurrentRequest();
        } elseif (!$request instanceof Request) {
            return false;
        }

        return str_starts_with($request->getPathInfo(), '/api');
    }

    public function isMainApplication(mixed $request = null): bool
    {
        if ($this->isProfiler($request)) return false;
        if ($this->isAdmin($request)) return false;
        if ($this->isUX($request)) return false;
        if ($this->isAPI($request)) return false;

        return true;
    }   
    
    public function isSecured(mixed $request = null): bool
    {
        if (!$request) {
            $request = $this->requestStack->getCurrentRequest();
        }
        if ($request instanceof KernelEvent) {
            $request = $request->getRequest();
        } elseif ($request instanceof RequestStack) {
            $request = $request->getCurrentRequest();
        } elseif (!$request instanceof Request) {
            return false;
        }

        $route = $this->getRouteName();
        if (!$route) {
            return false;
        }

        return str_starts_with($route, "security_");
    }

    public function isWdt(mixed $request = null): bool
    {
        if (!$request) {
            $request = $this->requestStack->getCurrentRequest();
        }
        if ($request instanceof KernelEvent) {
            $request = $request->getRequest();
        } elseif ($request instanceof RequestStack) {
            $request = $request->getCurrentRequest();
        } elseif (!$request instanceof Request) {
            return false;
        }

        $route = $this->getRouteName();
        if (!$route) {
            return false;
        }

        return str_starts_with($route, "_wdt");
    }

    public function isAdmin(mixed $request = null): bool
    {
        if (!$request) {
            $request = $this->requestStack->getCurrentRequest();
        }
        if ($request instanceof KernelEvent) {
            $request = $request->getRequest();
        } elseif ($request instanceof RequestStack) {
            $request = $request->getCurrentRequest();
        } elseif (!$request instanceof Request) {
            return false;
        }

        $route = $request->attributes->get("_route");
        if ($route && ($route === "security_rescue" || str_starts_with($route, "admin"))) {
            return true;
        }

        $controllerAttribute = $request->attributes->get("_controller");
        $array = is_array($controllerAttribute) ? $controllerAttribute : explode("::", $request->attributes->get("_controller") ?? "");
        $controller = explode("::", $array[0] ?? "")[0];

        $parents = [];

        $parent = $controller;
        while (class_exists($parent) && ($parent = get_parent_class($parent))) {
            $parents[] = $parent;
        }

        $adminParents = array_filter($parents, fn($c) => str_starts_with($c, "Base\Admin\Controller"));
        return !empty($adminParents);
    }

    public function getUrl(
        ?string $nameOrUrl = null,
        array $parameters = [],
        int $referenceType = self::ABSOLUTE_PATH
    ): string {
        $nameOrUrl ??= get_url();
        $nameOrUrl = trim($nameOrUrl);

        /* strip host if ABSOLUTE_PATH requested */
        if ($referenceType === self::ABSOLUTE_PATH) {
            $host = $this->getScheme() . '://' . $this->getHost();
            if (str_starts_with($nameOrUrl, $host)) {
                $nameOrUrl = preg_replace('#^.+://[^/]+#', '', $nameOrUrl);
            }
        }

        /* full URL already */
        if (filter_var($nameOrUrl, FILTER_VALIDATE_URL)) {
            return $nameOrUrl;
        }

        /* path handling */
        if (str_contains($nameOrUrl, '/')) {

            /* ABSOLUTE_URL + path */
            if ($referenceType === self::ABSOLUTE_URL) {

                // relative path → prepend baseDir
                if (!str_starts_with($nameOrUrl, '/')) {
                    $nameOrUrl = rtrim($this->getBaseDir(), '/') . '/' . $nameOrUrl;
                }

                // normalize
                $path = '/' . ltrim($nameOrUrl, '/');

                return compose_url(
                    machine: $this->getMachine(),
                    subdomain: $this->getSubdomain(),
                    domain: $this->getDomain(),
                    port: $this->getPort(),
                    path: $path
                );
            }

            /* ABSOLUTE_PATH */
            return '/' . ltrim($nameOrUrl, '/');
        }

        /* route name */
        return trim($this->generate($nameOrUrl, $parameters, $referenceType));
    }

    public function getAssetUrl(?string $nameOrUrl = null, ?string $packageName = null): string
    {
        return $this->assetTwigExtension->getAssetUrl($nameOrUrl ?? get_url(), $packageName);
    }

    public function getContext(): RequestContext
    {
        return $this->router->getContext();
    }

    public function setContext(RequestContext $context): void
    {
        $this->router->setContext($context);
    }

    public function getGenerator(): UrlGeneratorInterface
    {
        return $this->router->getGenerator();
    }

    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        return $this->router->generate($name, $parameters, $referenceType);
    }

    public function match(string $pathinfo): array
    {
        return $this->router->match($pathinfo);
    }

    public function matchRequest(Request $request): array
    {
        return $this->router->matchRequest($request);
    }

    public function getMatcher(): UrlMatcherInterface
    {
        return $this->router->getMatcher();
    }

    public function getLocalizer(): LocalizerInterface
    {
        return $this->localizer;
    }

    public function getRouteCollection(): RouteCollection
    {
        return $this->router->getRouteCollection();
    }

    public function getRequestUri(): ?string
    {
        return $this->getRequest() ? $this->getRequest()->getRequestUri() : $_SERVER["REQUEST_URI"] ?? null;
    }

    public function getRequest(): ?Request
    {
        return $this->requestStack->getCurrentRequest();
    }

    public function getMainRequest(): ?Request
    {
        return $this->requestStack->getMainRequest();
    }

    //
    // NB: This route variable is not same as attributes and...
    // ... it is computed based on compiled routes from generator (not matcher)
    protected array $routes = [];

    public function getRoute(?string $routeNameOrUrl = null): ?Route
    {
        if ($routeNameOrUrl === null) {
            $routeNameOrUrl = $this->getRequestUri();
        }

        $routeName = $this->getRouteName($routeNameOrUrl);

        $generator = $this->getGenerator();
        $lang = $this->localizer->getLocaleLang();
        $compiledRoutes = $generator->getCompiledRoutes();

        // Kept under the name of the route it is - a localized one under its locale's name
        // (thread_search.fr): kept under the canonical name, the language of the first page
        // that asked it was every later page's in a process answering several (a worker).
        $key = array_key_exists($routeName, $compiledRoutes) ? $routeName : $routeName . "." . $lang;
        if (array_key_exists($key, $this->routes)) {
            return $this->routes[$key];
        }

        $matcher = $this->getMatcher();
        $compiledRoute = $compiledRoutes[$key] ?? null;

        if ($compiledRoute !== null) {

            $args = array_transforms(fn($k, $v): array => [$k, in_array($k, [3, 4]) ? $matcher->getCompiledPath($v) : $v], $compiledRoute);
            $locale = $args[1]["_locale"] ?? null;
            $locale = $locale ? ["_locale" => $locale] : [];

            $search = array_map(fn($k) => "{" . $k . "}", array_keys($args[1]));
            $replace = array_values($args[1]);
            $args[4] = str_replace($search, $replace, $args[4]);

            $this->routes[$key] = new Route(
                $args[3],
                $args[1],
                array_merge($locale, $args[2]),
                [],
                $args[4],
                $args[5],
                $args[6]
            );

            return $this->routes[$key];
        }

        return null;
    }

    /** The routes read for a request, forgotten before the next one (ResetInterface, kernel.reset). */
    public function reset(): void
    {
        $this->routes = [];
    }

    /**
     * The scheme of the request being handled: get_url_scheme() of the main
     * request (Request::isSecure(), so a trusted proxy's X-Forwarded-Proto,
     * then HTTPS, USE_HTTPS, REQUEST_SCHEME), the scheme get_url() gives the
     * visited address and the site's routes. A web request not yet on the
     * stack: the same function on PHP's globals. A command, a worker or a
     * test with no request: https, unless the site sets HTTPS (or USE_HTTPS)
     * to a false value - PHP's globals say nothing of the scheme there.
     *
     * It is the scheme of Symfony's own routes (_profiler, _wdt...), the one
     * the host fallbacks' ports are filtered by (HTTPS_PORT or HTTP_PORT),
     * the IP restriction's redirection and app.site.scheme.
     * docs/decisions/router-scheme.md says why it read REQUEST_SCHEME as a
     * boolean (always https) until 3.x and what following the request moved.
     */
    public function getScheme(?string $locale = null, ?string $environment = null): string
    {
        $request = $this->requestStack->getMainRequest();
        if ($request !== null) {
            return get_url_scheme($request);
        }

        if (!$this->isCli()) {
            return get_url_scheme(new Request([], [], [], [], [], $_SERVER));
        }

        $https = $_ENV["HTTPS"] ?? $_SERVER["HTTPS"] ?? $_ENV["USE_HTTPS"] ?? $_SERVER["USE_HTTPS"] ?? null;
        if ($https === null || $https === "") {
            return "https";
        }

        return strtobool(is_bool($https) ? $https : (string) $https) || strcasecmp("https", (string) $https) == 0 ? "https" : "http";
    }

    public function getBaseDir(?string $locale = null, ?string $environment = null): string
    {
        $host = $this->getFallbackParameters($locale, $environment);
        if (array_key_exists("SYMFONY_PROJECT_DEFAULT_ROUTE_PATH", $_SERVER)) {
            return $_SERVER['SYMFONY_PROJECT_DEFAULT_ROUTE_PATH'];
        }

        if (!is_cli()) {
            $baseDir = $_SERVER['PHP_SELF'] ? dirname($_SERVER['PHP_SELF']) : null;
        }

        $baseDir ??= first($host["base_dir"] ?? []) ?? "";
        return $baseDir;
    }

    /** The fallback parameters already worked out, by main request (a WeakMap: gone with the request). */
    private ?\WeakMap $fallbackParameters = null;

    /**
     * The host fallbacks for a locale and an environment. Worked out once per main request for each
     * locale, environment and declared ports: a page asks for them through getHost(), getPort(),
     * getMachine()... at each address it makes - 179 times on the home of lesringostars, each reading
     * base.router.host_fallbacks five times from the parameter bag. Without a main request (a
     * command, a worker), worked out at each call as before.
     */
    protected function getFallbackParameters(?string $locale = null, ?string $environment = null): ?array
    {
        if (!$this->useFallbacks()) {
            return null;
        }

        $request = $this->requestStack->getMainRequest();
        if ($request === null) {
            return $this->resolveFallbackParameters($locale, $environment);
        }

        $key = $this->localizer->getLocale($locale) . "|" . $this->localizer->getLocaleLang($locale) . "|" . $environment . "|" . ($_ENV['HTTP_PORT'] ?? "") . "|" . ($_ENV['HTTPS_PORT'] ?? "");
        $this->fallbackParameters ??= new \WeakMap();
        $known = $this->fallbackParameters[$request] ?? [];
        if (!array_key_exists($key, $known)) {
            $known[$key] = $this->resolveFallbackParameters($locale, $environment);
            $this->fallbackParameters[$request] = $known;
        }

        return $known[$key];
    }

    private function resolveFallbackParameters(?string $locale, ?string $environment): ?array
    {
        $fallbacks   = array_search_by($this->parameterBag->get("base.router.host_fallbacks"), "locale", $this->localizer->getLocale($locale));
        $fallbacks ??= array_search_by($this->parameterBag->get("base.router.host_fallbacks"), "locale", $this->localizer->getLocaleLang($locale));
        $fallbacks ??= array_search_by($this->parameterBag->get("base.router.host_fallbacks"), "locale", $this->localizer->getDefaultLocale());
        $fallbacks ??= array_search_by($this->parameterBag->get("base.router.host_fallbacks"), "locale", $this->localizer->getDefaultLocaleLang());
        $fallbacks ??= array_search_by($this->parameterBag->get("base.router.host_fallbacks"), "locale", null) ?? [];

        if ($environment) {
            $fallbacks = array_filter($fallbacks, fn($h) => ($h["env"] ?? null) == $environment);
        }

        $fallback = first($fallbacks);
        $result = array_map(fn($h) => is_array($h) || $h === null ? $h : [$h], $fallback);

        // Check if port needs replacement due to HTTP/HTTPS vs current scheme
        if (isset($result['port'])) {
            $scheme = $this->getScheme($locale, $environment);
            $ports = is_array($result['port']) ? $result['port'] : [$result['port']];

            // The ports the site declares (HTTP_PORT, HTTPS_PORT of its .env files), else the defaults
            $validHttpPort = isset($_ENV['HTTP_PORT']) ? \json_decode($_ENV['HTTP_PORT'], true) : [80];
            $validHttpsPort = isset($_ENV['HTTPS_PORT']) ? \json_decode($_ENV['HTTPS_PORT'], true) : [443];

            // Filter out default ports for the current scheme
            $filteredPorts = array_filter($ports, function ($port) use ($scheme, $validHttpPort, $validHttpsPort) {
                $port = (int)$port;
                if ($scheme === 'https') {
                    return in_array($port, $validHttpsPort, true);
                } elseif ($scheme === 'http') {
                    return in_array($port, $validHttpPort, true);
                }
                return true;
            });

            // Pick the first valid port, or fallback to the first valid port for the scheme, or null
            if (!empty($filteredPorts)) {
                $result['port'] = $filteredPorts;
            } else {
                if ($scheme === 'https' && !empty($validHttpsPort)) {
                    $result['port'] = $validHttpsPort;
                } elseif ($scheme === 'http' && !empty($validHttpPort)) {
                    $result['port'] = $validHttpPort;
                } else {
                    $result['port'] = $ports;
                }
            }
        }

        return $result;
    }

    public function reducesOnFallback(?string $locale = null, ?string $environment = null): bool
    {
        $fallbacks   = array_search_by($this->parameterBag->get("base.router.host_fallbacks"), "locale", $this->localizer->getLocale($locale));
        $fallbacks ??= array_search_by($this->parameterBag->get("base.router.host_fallbacks"), "locale", $this->localizer->getLocaleLang($locale));
        $fallbacks ??= array_search_by($this->parameterBag->get("base.router.host_fallbacks"), "locale", $this->localizer->getDefaultLocale());
        $fallbacks ??= array_search_by($this->parameterBag->get("base.router.host_fallbacks"), "locale", $this->localizer->getDefaultLocaleLang());
        $fallbacks ??= array_search_by($this->parameterBag->get("base.router.host_fallbacks"), "locale", null) ?? [];

        if ($environment) {
            $fallbacks = array_filter($fallbacks, fn($h) => ($h["env"] ?? null) == $environment);
        }

        $fallback = first($fallbacks);
        // HTTP_REDUCTION, as the other host settings, is read from $_ENV, as AdvancedUrlMatcher and
        // AdvancedUrlGenerator read them: in $_SERVER an HTTP_* name is a request header (a client sending
        // "Reduction:" or "Port:" set it), and since symfony/dotenv 8.1.14 the .env files no longer put
        // HTTP_* names there at all, so the reduction to the fallback host was never made.
        return strtobool($fallback["reduction"] ?? $_ENV["HTTP_REDUCTION"] ?? false);
    }

    public function getHostFallback(?string $locale = null, ?string $environment = null): string
    {
        $host = $this->getFallbackParameters($locale, $environment);

        $machine = $host["machine"] ?? null;
        $machine = is_array($machine) && first($machine) != false ? first($machine) . "." : "";

        $subdomain = $host["subdomain"] ?? null;
        $subdomain = is_array($subdomain) && first($subdomain) != false ? first($subdomain) . "." : "";

        $domain = $host["domain"] ?? null;
        $domain = is_array($domain) && first($domain) != false ? first($domain) : "";

        return $machine . $subdomain . $domain ;
    }

    public function getHost(?string $locale = null, ?string $environment = null): string
    {
        $host = compose_url(null, null, null, $this->getMachine(), $this->getSubdomain(), $this->getDomain());
        return $host ?: $this->getHostFallback();
    }

    public function getPortFallbacks(?string $locale = null, ?string $environment = null): array
    {
        return $this->getFallbackParameters($locale, $environment)["port"] ?? [];
    }

    public function getPortFallback(?string $locale = null, ?string $environment = null): ?int
    {
        $portFallback = first($this->getPortFallbacks($locale, $environment));
        $scheme = $this->getScheme($locale, $environment);

        if ($scheme === 'https' && ($portFallback === null || $portFallback == 443)) {
            return null;
        }
        if ($scheme === 'http' && ($portFallback === null || $portFallback == 80)) {
            return null;
        }
        return $portFallback ? intval($portFallback) : null;
    }

    public function getPort(?string $locale = null, ?string $environment = null): ?int
    {
        $parsedUrl = parse_url2(get_url());
        $port = isset($parsedUrl["port"]) ? (int) $parsedUrl["port"] : null;

        // The port is judged by the scheme of the address it comes from (the
        // request's, as getScheme() now is too): getScheme() said https
        // whatever the request until 3.x, so the port of an http address was
        // checked against HTTPS_PORT and a site on http:8081
        // (HTTP_PORT='[8081]') was reduced to port 80.
        $scheme = $parsedUrl["scheme"] ?? $this->getScheme($locale, $environment);

        $httpsPorts = isset($_ENV['HTTPS_PORT']) ? (array) json_decode($_ENV['HTTPS_PORT'], true) : [443];
        $httpPorts  = isset($_ENV['HTTP_PORT'])  ? (array) json_decode($_ENV['HTTP_PORT'],  true) : [80];

        // A port the site declares for that scheme is its own; the fallbacks
        // (filtered by the same scheme) and the first declared port replace any other.
        $declared = $port !== null && in_array($port, array_map('intval', $scheme === 'https' ? $httpsPorts : $httpPorts), true);

        $fallbackPorts = $this->getPortFallbacks($locale, $environment);
        if (!$declared && count($fallbackPorts) && !in_array($port, array_map('intval', $fallbackPorts), true)) {
            $port = $this->getPortFallback($locale, $environment);
        }

        if ($port === null) {
            if ($scheme === 'https') $port = first($httpsPorts) ?? 443;
            else $port = first($httpPorts) ?? 80;
        }

        // Remove default ports for the scheme or if in the allowed list
        if($scheme === 'https' && count($httpsPorts) && !in_array((int) $port, $httpsPorts, true)) $port = first($httpsPorts);
        if($scheme === 'http'  && count($httpPorts)  && !in_array((int) $port, $httpPorts,  true)) $port = first($httpPorts);
        if (in_array($port, [80, 443], true)) $port = null;

        return (int) $port;
    }

    public function getMachineFallbacks(?string $locale = null, ?string $environment = null): array
    {
        return $this->getFallbackParameters($locale, $environment)["machine"] ?? [];
    }

    public function getMachineFallback(?string $locale = null, ?string $environment = null): ?string
    {
        $machineFallback = first($this->getMachineFallbacks($locale, $environment));
        return $machineFallback ?: null;
    }

    public function getMachine(?string $locale = null, ?string $environment = null): ?string
    {
        $parsedUrl = parse_url2(get_url());
        if (!in_array($parsedUrl["machine"] ?? null, $this->getMachineFallbacks())) {
            return $this->getMachineFallback();
        }

        return $parsedUrl["machine"] ?? null;
    }

    public function getSubdomainFallbacks(?string $locale = null, ?string $environment = null): array
    {
        return $this->getFallbackParameters($locale, $environment)["subdomain"] ?? [];
    }

    public function getSubdomainFallback(?string $locale = null, ?string $environment = null): ?string
    {
        $subdomainFallback = first($this->getSubdomainFallbacks($locale, $environment));
        return $subdomainFallback ?: null;
    }

    public function getSubdomain(?string $locale = null, ?string $environment = null): ?string
    {
        $parsedUrl = parse_url2(get_url());
        if (!in_array($parsedUrl["subdomain"] ?? null, $this->getSubdomainFallbacks())) {
            return $this->getSubdomainFallback();
        }

        return $parsedUrl["subdomain"] ?? null;
    }

    public function getDomainFallbacks(?string $locale = null, ?string $environment = null): array
    {
        return $this->getFallbackParameters($locale, $environment)["domain"] ?? ["localhost"];
    }

    public function getDomainFallback(?string $locale = null, ?string $environment = null): ?string
    {
        $domainFallback = first($this->getDomainFallbacks($locale, $environment));
        return $domainFallback ?: null;
    }

    /** The domain of the site's cookies: CookieDomain's rule (the request's domain when configured, else the first configured). */
    public function getDomain(?string $locale = null, ?string $environment = null): ?string
    {
        return CookieDomain::of((string) get_url(), array_values(array_filter($this->getDomainFallbacks(), 'is_string')));
    }

    public function getRouteIndex(): string
    {
        return $this->parameterBag->get("base.site.index") ?? $this->getRouteName("/");
    }

    public function getUrlIndex(): string
    {
        return $this->getUrl($this->getRouteIndex());
    }

    public function getRouteName(?string $routeUrl = null): ?string
    {
        if ($this->getRequestUri() && !$routeUrl) {
            return $this->getRouteName($this->getRequestUri());
        }
        if ($routeUrl && !str_contains($routeUrl, "/")) {
            return $routeUrl;
        }

        $routeMatch = $this->getRouteMatch($routeUrl) ?? [];
        $isLocalized = ($routeMatch["_locale"] ?? false) && $routeMatch["_locale"] != $this->localizer->getDefaultLocaleLang();
        return $routeMatch ? $routeMatch["_route"] . ($isLocalized ? "." . $routeMatch["_locale"] : "") : null;
    }

    public function getRouteGroups(string $routeNameOrUrl): array
    {
        $routeName = $this->getRouteName($routeNameOrUrl);

        $generator = $this->getGenerator();
        if ($generator instanceof AdvancedUrlGenerator) {
            return $generator->groups($routeName);
        }

        return $routeName ? [$routeName] : [];
    }

    public function getRouteMatch(?string $routeUrl = null): ?array
    {
        if ($routeUrl === null) {
            $routeUrl = $this->getRequestUri();
        }

        if (!$routeUrl) {
            return null;
        }

        // An address is matched as it would be visited: with GET, whatever the request asking (a sign-in's POST
        // reading back /admin/avatars, a GET-only route, matched nothing and sent the visitor home).
        $context = $this->getContext();
        $method = $context->getMethod();
        $context->setMethod('GET');
        try {
            return $this->match($routeUrl);
        } catch (ResourceNotFoundException|MethodNotAllowedException $e) {
            return null;
        } finally {
            $context->setMethod($method);
        }
    }

    public function getFirewallMap(): FirewallMapInterface
    {
        return $this->firewallMap;
    }

    public function hasFirewall(?string $routeUrl = null): ?bool
    {
        if ($routeUrl === null) {
            $routeUrl = $this->getRequestUri();
        }

        $matcher = $this->getMatcher();
        if ($matcher instanceof AdvancedUrlMatcher) {
            return $matcher->security($routeUrl);
        }

        return null;
    }

    public function getRouteFirewall(?string $routeUrl = null): ?FirewallConfig
    {
        if ($routeUrl === null) {
            $routeUrl = $this->getRequestUri();
        }

        $matcher = $this->getMatcher();
        if ($matcher instanceof AdvancedUrlMatcher) {
            return $matcher->firewall($routeUrl);
        }

        return null;
    }

    public function getRouteHash(string $routeNameOrUrl): string
    {
        $context = cast_to_array($this->getContext());
        array_pop_key("parameters", $context);
 
        return $routeNameOrUrl . ";" . serialize($context) . ";" . $this->localizer->getLocaleLang();
    }

    public function redirect(string $urlOrRoute, array $routeParameters = [], int $state = 302, array $headers = []): RedirectResponse
    {
        if (filter_var($urlOrRoute, FILTER_VALIDATE_URL) || str_contains($urlOrRoute, "/")) {
            return new RedirectResponse($urlOrRoute);
        }

        return new RedirectResponse($this->generate($urlOrRoute, $routeParameters), $state, $headers);
    }

    public function redirectToRoute(string $routeName, array $routeParameters = [], int $state = 302, array $headers = []): RedirectResponse
    {
        $routeNameBak = $routeName;

        $callback = null;
        if (array_key_exists("callback", $headers)) {
            $callback = $headers["callback"];
            if (!is_callable($callback)) {
                throw new InvalidArgumentException("header variable \"callback\" must be callable, value received: " . (is_object($callback) ? get_class($callback) : gettype($callback)));
            }

            unset($headers["callback"]);
        }

        $url = $this->generate($routeName, $routeParameters, 0) ?? $routeName;
        $routeName = $this->getRouteName($url);

        if (!$routeName) {
            throw new RouteNotFoundException(sprintf('Unable to generate a URL for the named route "%s" as such route does not exist.', $routeNameBak));
        }

        if ($routeName == $this->getRouteName()) {
            if ($this->getRouteIndex() == $this->getRouteName()) {
                throw new LogicException("Index page is not accessible.");
            }

            return $this->redirectToRoute($this->getRouteIndex());
        }

        $response = new RedirectResponse($url, $state, $headers);

        // Callable action if redirection happens
        if (is_callable($callback)) {
            $callback();
        }

        return $response;
    }

    public function redirectEvent(Event $event, string $routeName, array $routeParameters = [], int $state = 302, array $headers = []): bool
    {
        if (!method_exists($event, "setResponse")) {
            return false;
        }

        $routeNameBak = $routeName;

        $exceptions = [];
        if (array_key_exists("exceptions", $headers)) {
            $exceptions = $headers["exceptions"];
            if (!is_string($exceptions) && !is_array($exceptions)) {
                throw new InvalidArgumentException("header variable \"exceptions\" must be of type \"array\" or \"string\", value received: " . (is_object($exceptions) ? get_class($exceptions) : gettype($exceptions)));
            }

            unset($headers["exceptions"]);
        }

        $callback = null;
        if (array_key_exists("callback", $headers)) {
            $callback = $headers["callback"];
            if (!is_callable($callback)) {
                throw new InvalidArgumentException("header variable \"callback\" must be callable, value received: " . (is_object($callback) ? get_class($callback) : gettype($callback)));
            }

            unset($headers["callback"]);
        }

        $url = $this->generate($routeName, $routeParameters) ?? $routeName;
        $routeName = $this->getRouteName($url);
        if (!$routeName) {
            throw new RouteNotFoundException(sprintf('Unable to generate a URL for the named route "%s" as such route does not exist.', $routeNameBak));
        }

        $exceptions = is_string($exceptions) ? [$exceptions] : $exceptions;

        foreach ($exceptions as $pattern) {
            if (preg_match($pattern, $this->getRouteName())) {
                return false;
            }
        }

        $response = new RedirectResponse($url, $state, $headers);
        $event->setResponse($response);

        // Callable action if redirection happens
        if (is_callable($callback)) {
            $callback();
        }

        return true;
    }

    public function reloadRequest(?Request $request = null): RedirectResponse
    {
        $request = $request ?? $this->getRequest();
        return $this->redirect($request->get('_route'));
    }
}
