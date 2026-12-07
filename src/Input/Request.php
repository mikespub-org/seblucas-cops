<?php

/**
 * COPS (Calibre OPDS PHP Server) class file
 *
 * @license    GPL v2 or later (https://www.gnu.org/licenses/gpl.html)
 * @author     Sébastien Lucas <sebastien@slucas.fr>
 * @author     mikespub
 */

namespace SebLucas\Cops\Input;

use SebLucas\Cops\Calibre\BookShelf;
use SebLucas\Cops\Calibre\Filter;
use SebLucas\Cops\Handlers\BaseHandler;
use SebLucas\Cops\Handlers\HtmlHandler;
use SebLucas\Cops\Handlers\JsonHandler;
use SebLucas\Cops\Language\Translation;
use SebLucas\Cops\Output\Response;

/**
 * Summary of Request
 * @todo class Request extends \Symfony\Component\HttpFoundation\Request ?
 */
class Request
{
    use HasConfigTrait;

    public const HANDLER_PARAM = "_handler";
    public const ROUTE_PARAM = "_route";
    public const SYMFONY_REQUEST = '\Symfony\Component\HttpFoundation\Request';

    /** @var array<mixed> */
    public array $urlParams = [];
    /** @var array<mixed> */
    public array $serverParams = [];
    /** @var array<mixed> */
    public array $queryParams = [];
    /** @var array<mixed> */
    public array $postParams = [];
    /** @var array<mixed> */
    public array $cookieParams = [];
    /** @var array<mixed> */
    public array $fileParams = [];
    protected bool $parsed = true;
    /** @var string|null */
    public $content = null;
    /** @var string|null */
    public $locale = null;
    /** @var SessionInterface|null */
    public $session = null;
    public bool $invalid = false;

    /**
     * Summary of __construct
     * @param bool $parse used by build()
     */
    public function __construct($parse = true)
    {
        // Validate path early
        $this->validatePath();
        // @todo remove from constructor?
        $this->parseParams($parse);
    }

    /**
     * Summary of useServerSideRendering
     * @return bool|int
     */
    public function render()
    {
        return preg_match('/' . $this->config('server_side_render') . '/', $this->agent())
            || $this->method() == 'POST'
            || $this->isMarkdown();
    }

    /**
     * Summary of method
     * @return string
     */
    public function method()
    {
        return $this->server('REQUEST_METHOD') ?? 'GET';
    }

    /**
     * Summary of agent
     * @return string
     */
    public function agent()
    {
        return $this->server('HTTP_USER_AGENT') ?? "";
    }

    /**
     * Summary of language
     * @return ?string
     */
    public function language()
    {
        return $this->server('HTTP_ACCEPT_LANGUAGE');
    }

    /**
     * Summary of locale
     * @return string
     */
    public function locale()
    {
        if (!isset($this->locale)) {
            [$this->locale, ] = Translation::getLangAndTranslationFile($this->language(), $this->getConfig());
        }
        return $this->locale;
    }

    /**
     * Summary of path
     * @param string $default
     * @return string
     */
    public function path($default = '')
    {
        return $this->server('PATH_INFO') ?? $default;
    }

    /**
     * Summary of script
     * @return ?string
     */
    public function script()
    {
        return $this->server('SCRIPT_NAME');
    }

    /**
     * Summary of uri
     * @return ?string
     */
    public function uri()
    {
        return $this->server('REQUEST_URI');
    }

    /**
     * Summary of query
     * @return ?string
     */
    public function query()
    {
        return $this->server('QUERY_STRING') ?? parse_url($this->uri() ?? '', PHP_URL_QUERY);
    }

    /**
     * Validate request path
     */
    public function validatePath(): void
    {
        // check for relative paths somewhere in templates
        if (str_contains($this->path(), '/index.php')) {
            $error = "Invalid relative path '{$this->path()}' from '{$this->template()}' template";
            error_log("COPS: " . $error);
            // this will call exit()
            $response = Response::sendError($this, $error);
            $response->send();
            exit;
        }
    }

    /**
     * Summary of parseParams
     * @param bool $parse used by build()
     * @return void
     */
    public function parseParams($parse = true)
    {
        $this->parsed = $parse;
        $this->urlParams = [];
        if (!$this->parsed) {
            return;
        }
        $this->serverParams = $_SERVER;
        $this->queryParams = $_GET;
        $this->postParams = $_POST;
        $this->cookieParams = $_COOKIE;
        $this->fileParams = $_FILES;
        // Note: do not use this in combination with $this->content() - see GraphQLExecutor::runQuery()
        if (in_array($this->method(), ['PUT', 'DELETE', 'PATCH', 'QUERY'])) {
            [$post, $files] = request_parse_body();  // PHP 8.4+
            if (!empty($post)) {
                $this->postParams = array_merge($this->postParams, $post);
            }
            if (!empty($files)) {
                $this->fileParams = array_merge($this->fileParams, $files);
            }
        }
        if (!empty($this->queryParams)) {
            foreach ($this->queryParams as $name => $value) {
                // remove ajax timestamp for jQuery cache = false
                // remove internal _handler, _route, _resource etc. params
                if (str_starts_with($name, '_')) {
                    continue;
                }
                $this->urlParams[$name] = $value;
            }
        }
        // get virtual library from option (see customize)
        if (!isset($this->urlParams['vl']) && !empty($this->option('virtual_library'))) {
            if (!is_array($this->config('calibre_directory', null))) {
                $this->urlParams['vl'] = $this->option('virtual_library');
            }
        }
        if (!empty($this->config('calibre_user_database'))) {
            $user = $this->getUserName();
            // @todo use restriction etc. from Calibre user database
        }
    }

    /**
     * Set path for route matching
     * @param string $path
     * @return Request
     */
    public function setPath($path)
    {
        $this->serverParams['PATH_INFO'] = $path;
        return $this;
    }

    /**
     * Set params for match of /handler/{path:.*} with default page handler - see RestApiHandler, FeedHandler etc.
     * @param array<mixed> $params from Routing::match('/' . $params['path'])
     * @param bool $clearPath remove 'path' from urlParams if not set here
     * @return Request
     */
    public function setParams($params, $clearPath = true)
    {
        foreach ($params as $param => $value) {
            $this->set($param, $value);
        }
        // remove /handler/{path:.*} param from current request
        if ($clearPath && empty($params['path']) && $this->get('path')) {
            $this->set('path', null);
        }
        return $this;
    }

    /**
     * Summary of hasFilter
     * @return bool
     */
    public function hasFilter()
    {
        // see list of acceptable filter params in Filter.php
        $find = Filter::URL_PARAMS;
        return !empty(array_intersect_key($find, $this->urlParams));
    }

    /**
     * Summary of getFilterParams
     * @return array<mixed>
     */
    public function getFilterParams()
    {
        // see list of acceptable filter params in Filter.php
        $find = Filter::URL_PARAMS;
        return array_intersect_key($this->urlParams, $find);
    }

    /**
     * Summary of get
     * @param string $key
     * @param mixed $default
     * @param ?string $pattern
     * @return mixed
     */
    public function get($key, $default = null, $pattern = null): mixed
    {
        if (!empty($this->urlParams) && isset($this->urlParams[$key]) && $this->urlParams[$key] != '') {
            if (!isset($pattern) || preg_match($pattern, (string) $this->urlParams[$key])) {
                return $this->urlParams[$key];
            }
        }
        return $default;
    }

    /**
     * Summary of set
     * @param string $name
     * @param mixed $value
     * @return static
     */
    public function set($name, $value)
    {
        $this->urlParams[$name] = $value;
        return $this;
    }

    /**
     * Summary of post - value can be empty or null here
     * @param string $key
     * @param mixed $default
     * @param ?string $pattern
     * @return mixed
     */
    public function post($key, $default = null, $pattern = null)
    {
        if (!empty($this->postParams) && array_key_exists($key, $this->postParams)) {
            if (!isset($pattern) || preg_match($pattern, (string) $this->postParams[$key])) {
                return $this->postParams[$key];
            }
        }
        return $default;
    }

    /**
     * Summary of server
     * @param string $name
     * @return mixed
     */
    public function server($name)
    {
        return $this->serverParams[$name] ?? null;
    }

    /**
     * Summary of cookie
     * @param string $name
     * @return mixed
     */
    public function cookie($name)
    {
        return $this->cookieParams[$name] ?? null;
    }

    /**
     * Summary of files
     * @param string $name
     * @return mixed
     */
    public function files($name)
    {
        return $this->fileParams[$name] ?? null;
    }

    /**
     * Summary of content
     * @return mixed
     */
    public function content()
    {
        if (!isset($this->content)) {
            $this->content = file_get_contents('php://input');
        }
        return $this->content;
    }

    /**
     * Summary of option
     * @param string $option
     * @return mixed
     */
    public function option($option)
    {
        // cookie has precedence over config for selected keys here
        $default = $this->config($option);
        $value = $this->cookie($option);
        if (!is_null($value)) {
            if (!is_null($default) && is_array($default)) {
                return explode(',', (string) $value);
            } elseif (!preg_match('/[^A-Za-z0-9\-_.@()]/', (string) $value)) {
                return $value;
            }
        }
        // @todo use session or default here? see PageCustomize()
        //$session = $this->getSession();
        //$default = $this->config('customize', []);
        if (!is_null($default)) {
            return $default;
        }

        return '';
    }

    /**
     * Summary of style
     * @return string
     */
    public function style()
    {
        $style = $this->option('style');
        if (!preg_match('/[^A-Za-z0-9\-_]/', (string) $style)) {
            return 'templates/' . $this->template() . '/styles/style-' . $style . '.css';
        }
        return 'templates/' . $this->config('template') . '/styles/style-' . $this->config('style') . '.css';
    }

    /**
     * Summary of template
     * @return string
     */
    public function template()
    {
        $template = $this->option('template');
        if (!preg_match('/[^A-Za-z0-9\-_]/', (string) $template) && is_dir($this->config('templates_directory') . "{$template}/")) {
            return $template;
        }
        return $this->config('template');
    }

    /**
     * Summary of getIntOrNull
     * @param string $name
     * @return ?int
     */
    protected function getIntOrNull($name)
    {
        $value = $this->get($name, null, '/^\d+$/');
        if (!is_null($value)) {
            return (int) $value;
        }
        return null;
    }

    /**
     * Summary of getId
     * @param string $name
     * @return ?int
     */
    public function getId($name = 'id')
    {
        return $this->getIntOrNull($name);
    }

    /**
     * Summary of getIdList
     * @param string $name
     * @return array{0: array<mixed>|null, 1: bool}
     */
    public function getIdList($name = 'idlist')
    {
        $idlist = $this->get($name);
        if (empty($idlist)) {
            if ($this->method() == 'QUERY') {
                $idlist = $this->post($name);
                if (empty($idlist)) {
                    return [null, true];
                }
            } else {
                return [null, true];
            }
        }
        $flat = false;
        // flat '17,19' / [17,19]: default database
        if (!is_array($idlist)) {
            $idlist = explode(',', (string) $idlist);
            $flat = true;
        } elseif (array_is_list($idlist) && !array_any($idlist, fn($id) => str_contains($id, ','))) {  // PHP 8.4+
            // distinguish between idlist[]=19&idlist[]=17 (flat) and idlist[0]=19&idlist[1]=17 (grouped)
            $query = $this->query() ?? '';
            if (str_contains($query, 'idlist[]=')) {
                $flat = true;
            }
        } else {
            // nested idlist[<db>]=<csv>: each group handled via per-database BookList instance
        }
        return [$idlist, $flat];
    }

    /**
     * Summary of database
     * @return ?int
     */
    public function database()
    {
        return $this->getIntOrNull('db');
    }

    /**
     * Summary of getBookShelf
     * @param string $name
     * @return string|null
     */
    public function getBookShelf($name = 'shelf')
    {
        if (!BookShelf::isServerShelvesEnabled($this->getConfig())) {
            return null;
        }
        $shelfId = $this->get($name, null, '/^[\w -]+$/');
        return $shelfId;
    }

    /**
     * Summary of getVirtualLibrary
     * @param bool $strip
     * @return int|string|null
     */
    public function getVirtualLibrary($strip = false)
    {
        $libraryId = $this->get('vl', null);
        if (empty($libraryId)) {
            return null;
        }
        // URL format: ...&vl=2.Short_Stories_in_English
        if ($strip && str_contains((string) $libraryId, '.')) {
            [$libraryId, $slug] = explode('.', (string) $libraryId);
        }
        return $libraryId;
    }

    /**
     * Summary of getUserName
     * @param ?string $name
     * @return string|null
     */
    public function getUserName($name = null)
    {
        $http_auth_user = $this->config('http_auth_user', 'PHP_AUTH_USER');
        $name ??= $this->server($http_auth_user);
        return $name;
    }

    /**
     * Summary of setUserName
     * @param ?string $name
     * @return void
     */
    public function setUserName($name = null)
    {
        $http_auth_user = $this->config('http_auth_user', 'PHP_AUTH_USER');
        $this->serverParams[$http_auth_user] = $name;
    }

    /**
     * Summary of getSorted
     * @param ?string $default
     * @return ?string
     */
    public function getSorted($default = null)
    {
        return $this->get('sort', $default, '/^\w+(\s+(asc|desc)|)$/i');
        // ?? $this->option('sort');
    }

    /**
     * Get handler class corresponding to _handler param
     * @see \SebLucas\Cops\Framework\RequestContext::resolveHandlerName()
     * @return class-string<BaseHandler>
     */
    public function getHandler()
    {
        // we have a handler already
        if (!empty($this->urlParams[self::HANDLER_PARAM])) {
            // return Route::getHandler($this->urlParams[self::HANDLER_PARAM]);
            return $this->urlParams[self::HANDLER_PARAM];
        }
        if ($this->isAjax()) {
            return JsonHandler::class;
        }
        // use default handler
        return HtmlHandler::class;
    }

    /**
     * Summary of getCleanParams
     * @return array<string, mixed>
     */
    public function getCleanParams()
    {
        $params = $this->urlParams;
        // keep title for route links
        //unset($params['title']);
        unset($params['_']);
        unset($params['n']);
        unset($params['complete']);
        // override in $handler::route() etc. if needed
        //unset($params[self::HANDLER_PARAM]);
        //unset($params[self::ROUTE_PARAM]);
        return $params;
    }

    /**
     * Summary of getApiKey
     * @return string
     */
    public function getApiKey()
    {
        // If you send header X-Api-Key from your client, the web server will turn this into HTTP_X_API_KEY
        // For Nginx proxy configurations you may need to add something like this:
        // proxy_set_header X-Api-Key $http_x_api_key;
        return $this->server('HTTP_X_API_KEY') ?? '';
    }

    /**
     * Summary of hasValidApiKey
     * @return bool
     */
    public function hasValidApiKey()
    {
        if (empty($this->config('api_key')) || $this->config('api_key') !== $this->getApiKey()) {
            return false;
        }
        return true;
    }

    /**
     * Summary of getSession
     * @return SessionInterface|null
     */
    public function getSession()
    {
        return $this->session;
    }

    /**
     * Summary of setSession
     * @param SessionInterface|null $session
     * @return void
     */
    public function setSession($session)
    {
        $this->session = $session;
    }

    /**
     * Summary of isAjax
     * @return bool
     */
    public function isAjax()
    {
        // for jquery etc. if passed along by proxy
        if ($this->server('HTTP_X_REQUESTED_WITH') == 'XMLHttpRequest') {
            return true;
        }
        // for fetch etc. if Accept header is specified
        if (str_contains($this->server('HTTP_ACCEPT') ?? '', 'application/json')) {
            return true;
        }
        // @todo https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Sec-Fetch-Mode
        return false;
    }

    /**
     * Summary of isMarkdown
     * @return bool
     */
    public function isMarkdown()
    {
        return str_contains($this->server('HTTP_ACCEPT') ?? '', 'text/markdown');
    }

    /**
     * Summary of isJson
     * @return bool
     */
    public function isJson()
    {
        // set in parseParams() based on isAjax()
        $handler = $this->getHandler();
        if ($handler::HANDLER == 'json') {
            return true;
        }
        return false;
    }

    /**
     * Summary of isFeed
     * @return bool
     */
    public function isFeed()
    {
        // set in parseParams() based on Routing::match()
        $handler = $this->getHandler();
        if (in_array($handler::HANDLER, ['feed', 'opds'])) {
            return true;
        }
        return false;
    }

    /**
     * Summary of build
     * @param array<mixed> $params ['db' => $db, 'page' => $pageId, 'id' => $id, 'query' => $query, 'n' => $n]
     * @param class-string<BaseHandler>|null $handler
     * @param ?array<mixed> $server
     * @param ?array<mixed> $post
     * @param ?array<mixed> $cookies
     * @param ?array<mixed> $files
     * @return Request
     */
    public static function build($params = [], $handler = null, $server = null, $post = null, $cookies = null, $files = null)
    {
        // ['db' => $db, 'page' => $pageId, 'id' => $id, 'query' => $query, 'n' => $n]
        if (!empty($handler)) {
            // make sure we have an actual class-string here
            $params[self::HANDLER_PARAM] ??= $handler;
        }
        $request = new self(false);
        $request->setParams($params, false);
        $request->queryParams = $params;
        if (isset($server)) {
            $request->serverParams = $server;
        }
        if (isset($post)) {
            $request->postParams = $post;
        }
        if (isset($cookies)) {
            $request->cookieParams = $cookies;
        }
        if (isset($files)) {
            $request->fileParams = $files;
        }
        return $request;
    }
}
