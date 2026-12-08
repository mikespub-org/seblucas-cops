<?php

/**
 * COPS (Calibre OPDS PHP Server) class file
 *
 * @license    GPL v2 or later (https://www.gnu.org/licenses/gpl.html)
 * @author     Sébastien Lucas <sebastien@slucas.fr>
 * @author     mikespub
 */

namespace SebLucas\Cops\Framework;

use SebLucas\Cops\Database\DatabaseContext;
use SebLucas\Cops\Handlers\HandlerManager;
use SebLucas\Cops\Handlers\BaseHandler;
use SebLucas\Cops\Input\Config;
use SebLucas\Cops\Input\Request;
use SebLucas\Cops\Input\RequestConfig;
use SebLucas\Cops\Input\SessionInterface;
use SebLucas\Cops\Input\Session;
use SebLucas\Cops\Output\Response;
use SebLucas\Cops\Routing\RouterInterface;
use SebLucas\Cops\Routing\Routing;
use SebLucas\Cops\Routing\UriGenerator;

/**
 * Summary of RequestContext
 */
class RequestContext
{
    /** @var class-string */
    public static $sessionClass = Session::class;

    private Request $request;
    private HandlerManager $manager;
    private RouterInterface $router;
    /** @var array<mixed> */
    private ?array $matchParams = null;
    private ?BaseHandler $handler = null;
    private RequestConfig $config;
    private bool $configLoaded = false;
    private ?DatabaseContext $dbContext = null;
    private string $locale;
    private ?SessionInterface $session = null;

    public function __construct(Request $request, ?HandlerManager $manager = null, ?RouterInterface $router = null)
    {
        $this->request = $request;
        $this->manager = $manager ?? new HandlerManager();
        $this->router = $router ?? new Routing();
        $this->config = $this->request->getConfig() ?? new RequestConfig();
        $this->configLoaded = $this->request->getConfig() !== null;
        // @todo (re)set locale after updateConfig()
        $this->locale = $this->request->locale();
        $this->initializeContext();
    }

    protected function initializeContext(): void
    {
        // @todo set locale for Route Slugger per request
        UriGenerator::setLocale($this->locale);
        UriGenerator::setScriptName((string) $this->request->script());
    }

    /**
     * Summary of matchRequest
     * @return array<mixed>
     */
    public function matchRequest(): array
    {
        if (isset($this->matchParams)) {
            return $this->matchParams;
        }

        try {
            $path = $this->request->path();
            $method = $this->request->method();

            // Try to match the route
            $this->matchParams = $this->router->match($path, $method);
            if (!isset($this->matchParams)) {
                error_log("COPS: Invalid request path '$path' from template " . $this->request->template());
                // delay reporting error until we're back in Framework
                $this->request->invalid = true;
                $this->matchParams = [];
            }

            // Update request with matched parameters
            $this->updateRequest($this->matchParams);

            return $this->matchParams;
        } catch (\Throwable $e) {
            // Return default route match for error handling
            $this->request->invalid = true;
            $this->matchParams = [
                Request::HANDLER_PARAM => 'error',
                'error' => $e->getMessage(),
            ];
            return $this->matchParams;
        }
    }

    /**
     * Update request parameters after route matching
     * @param array<mixed> $params from router match()
     */
    public function updateRequest($params): Request
    {
        $default = $this->manager->getHandlerClass('html');
        if (empty($params[Request::HANDLER_PARAM])) {
            $params[Request::HANDLER_PARAM] = $default;
        }
        // JsonHandler uses same routes as HtmlHandler - see util.js
        if (($params[Request::HANDLER_PARAM] == $default || $params[Request::HANDLER_PARAM] === 'html') && $this->request->isAjax()) {
            $params[Request::HANDLER_PARAM] = $this->manager->getHandlerClass('json');
        }
        foreach ($params as $name => $value) {
            $this->request->set($name, $value);
        }
        $this->matchParams = $params;
        return $this->request;
    }

    /**
     * Load user- and/or database-specific config after request match & update + authentication
     * @todo also load cookie options and/or session values for specific keys?
     * @see \SebLucas\Cops\Middleware\AuthMiddleware::checkUserAuthentication()
     */
    public function updateConfig(): RequestConfig
    {
        // first load user-specific config in case they have their own database(s)
        $username = $this->request->getUserName();
        if (!empty($username)) {
            $config = Config::getUserConfig($username);
            if (!empty($config)) {
                $this->config->load($config);
            }
        }
        // then load database- (and user-) specific config
        $database = $this->request->database();
        $config = Config::getDatabaseConfig($database, $username);
        if (!empty($config)) {
            $this->config->load($config);
        }
        $this->request->setConfig($this->config);
        $this->configLoaded = true;
        $this->dbContext = null;
        // (re)set locale after updateConfig()
        $this->request->locale = null;
        $this->locale = $this->request->locale();
        UriGenerator::setLocale($this->locale);
        return $this->config;
    }

    public function resolveHandler(): BaseHandler
    {
        if ($this->handler) {
            return $this->handler;
        }

        // Get handler name based on request state
        $handlerName = $this->resolveHandlerName();

        try {
            $this->handler = $this->manager->createHandler($handlerName, $this);
            return $this->handler;
        } catch (\RuntimeException $e) {
            // Fallback to error handler
            //return $this->createErrorHandler($e);
            $this->handler = $this->manager->createHandler('error', $this);
            return $this->handler;
        }
    }

    /**
     * Prepare a pre-matched request from an external framework (update params, load config, resolve handler)
     * @param array<mixed> $params matched route parameters
     */
    public function resolveMatchedHandler(array $params = []): BaseHandler
    {
        $this->updateRequest($params);
        $this->updateConfig();
        return $this->resolveHandler();
    }

    /**
     * Handle a pre-matched request from an external framework
     * @param array<mixed> $params matched route parameters
     */
    public function handleMatchedRequest(array $params = []): Response
    {
        $handler = $this->resolveMatchedHandler($params);
        return $handler->handle($this->request);
    }

    protected function resolveHandlerName(): string
    {
        // 1. Check if request is invalid
        if ($this->request->invalid) {
            return 'error';
        }

        // 2. Check matched route handler
        if ($this->matchParams && !empty($this->matchParams[Request::HANDLER_PARAM])) {
            return $this->matchParams[Request::HANDLER_PARAM];
        }

        // 3. Check request parameters
        if (!empty($this->request->urlParams[Request::HANDLER_PARAM])) {
            $name = $this->request->urlParams[Request::HANDLER_PARAM];
            return $name;
        }

        // 4. Content negotiation
        if ($this->request->isJson() || $this->request->isAjax()) {
            return 'json';
        }

        // 5. Default handler
        return 'html';
    }

    /**
     * Summary of createHandler - not used
     * @deprecated 4.4.1 use HandlerManager::createHandler() instead
     * @param class-string<BaseHandler> $handlerClass
     * @return BaseHandler
     */
    protected function createHandler(string $handlerClass): BaseHandler
    {
        // Create handler instance with context
        $handler = new $handlerClass($this);

        return $handler;
    }

    /**
     * Summary of generateUrl - not used
     * @deprecated 4.4.1 use UriGenerator::generate() instead
     * @param string $name
     * @param array<mixed> $params
     * @return string
     */
    public function generateUrl(string $name, array $params = []): string
    {
        // Merge current route parameters with new ones
        //if ($this->matchParams) {
        //    $params = array_merge($this->matchParams, $params);
        //}

        try {
            return $this->router->generate($name, $params);
        } catch (\Throwable $e) {
            // Fallback to query string URL
            return $this->generateQueryStringUrl($params);
        }
    }

    /**
     * Summary of generateQueryStringUrl
     * @deprecated 4.4.1 use UriGenerator instead
     * @param array<mixed> $params
     * @return string
     */
    protected function generateQueryStringUrl(array $params): string
    {
        $baseUrl = UriGenerator::absolute('');
        $queryString = http_build_query($params);
        return $baseUrl . ($queryString ? '?' . $queryString : '');
    }

    // Accessor methods
    public function setRequest(Request $request): void
    {
        $this->request = $request;
        // reset request-derived state while preserving config, session, and handler
        $this->dbContext = null;
        $this->matchParams = null;
        if ($this->configLoaded && $this->request->getConfig() === null) {
            $this->request->setConfig($this->config);
        }
        $this->locale = $this->request->locale();
        $this->initializeContext();
    }

    public function getRequest(): Request
    {
        return $this->request;
    }

    /**
     * Get request instance with optional path and params
     * @param array<string, mixed> $params
     */
    public function newRequest(string $path = '', array $params = []): Request
    {
        // inherit globals from original request here!
        $request = new Request();
        // set path and params in request
        if (!empty($path)) {
            $request->setPath($path);
        }
        if (!empty($params)) {
            $request->setParams($params, false);
        }

        // reset context for static calls in tests
        $context = clone $this;
        $context->setRequest($request);

        // match route and update request with matched parameters
        $params = $context->matchRequest();
        // return request
        return $context->getRequest();
    }

    public function getHandler(): ?BaseHandler
    {
        return $this->handler;
    }

    public function getConfig(): RequestConfig
    {
        return $this->config;
    }

    public function getDbContext(): DatabaseContext
    {
        // for static field resolvers in GraphQLExecutor
        return $this->dbContext ??= new DatabaseContext($this->request->database(), $this->config);
    }

    public function getSession(): SessionInterface
    {
        $this->session ??= new self::$sessionClass();
        return $this->session;
    }

    public function setSession(SessionInterface $session): void
    {
        $this->session = $session;
    }

    public function getHandlerManager(): HandlerManager
    {
        return $this->manager;
    }

    public function getRouter(): RouterInterface
    {
        return $this->router;
    }

    /**
     * Summary of getRoutes
     * @return array<string, mixed>
     */
    public function getRoutes(): array
    {
        return $this->router->getRouteCollection()?->all() ?? [];
    }
}
