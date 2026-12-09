<?php

/**
 * COPS (Calibre OPDS PHP Server) class file
 *
 * @license    GPL v2 or later (https://www.gnu.org/licenses/gpl.html)
 * @author     Sébastien Lucas <sebastien@slucas.fr>
 * @author     mikespub
 */

namespace SebLucas\Cops\Handlers;

use SebLucas\Cops\Database\DatabaseException;
use SebLucas\Cops\Middleware\ConnectMiddleware;
use SebLucas\Cops\Output\OpdsRenderer;
use SebLucas\Cops\Output\Response;
use SebLucas\Cops\Pages\PageId;
use InvalidArgumentException;
use Throwable;

/**
 * Handle OPDS 1.2 feed
 * URL format: index.php/feed?page={page}&query={query}&...
 */
class FeedHandler extends BaseHandler
{
    public const HANDLER = "feed";
    public const PREFIX = "/feed";
    public const PARAMLIST = ["page", "id", "path"];
    public const SEARCH = "feed-search";

    public static function getRoutes()
    {
        return [
            //"feed-page-id" => ["/feed/{page:\w+}/{id}"],
            "feed-search" => ["/feed/search", ["page" => "search"]],
            "feed-page" => ["/feed/{page:\w+}"],
            "feed-path" => ["/feed/{path:.+}"],
            "feed" => ["/feed"],
        ];
    }

    public static function getMiddleware()
    {
        return [
            ConnectMiddleware::class,
        ];
    }

    public function handle($request)
    {
        // deal with /handler/{path:.*}
        $path = $request->get('path');
        if (!empty($path)) {
            // match path against default page handler
            $params = $this->getContext()->getRouter()->match('/' . $path);
            if (!isset($params)) {
                return Response::sendError($request, 'Unknown path for feed: ' . $path);
            }
            // set actual path params in request
            $request->setParams($params);
        }
        $page = $request->get('page', PageId::INDEX);
        // @todo identify when query param should be ignored, e.g. /feed/authors/3/Lewis_Carroll?query=car - see #187
        $query = $request->get('query');
        if ($query) {
            $page = PageId::OPENSEARCH_QUERY;
        }
        // @todo handle special case of OPDS not expecting filter while HTML does better
        $request->set('filter', null);

        // set session connected in ConnectMiddleware

        $response = new Response(Response::MIME_TYPE_XML);

        $opdsRenderer = new OpdsRenderer($request, $response);

        switch ($page) {
            case PageId::OPENSEARCH:
            case PageId::SEARCH:
                return $response->setContent($opdsRenderer->getOpenSearch($request));
            default:
                break;
        }
        try {
            $currentPage = PageId::getPage($page, $request);
            return $response->setContent($opdsRenderer->render($currentPage, $request));
        } catch (DatabaseException $e) {
            return Response::sendDbCheck($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return Response::notFound($request, $e->getMessage());
        } catch (Throwable $e) {
            error_log($e);
            return Response::sendError($request, $e->getMessage());
        }
    }
}
