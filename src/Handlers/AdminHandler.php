<?php

/**
 * COPS (Calibre OPDS PHP Server) class file
 *
 * @license    GPL v2 or later (https://www.gnu.org/licenses/gpl.html)
 * @author     Sébastien Lucas <sebastien@slucas.fr>
 * @author     mikespub
 */

namespace SebLucas\Cops\Handlers;

use SebLucas\Cops\Database\DatabaseContext;
use SebLucas\Cops\Input\Config;
use SebLucas\Cops\Input\Request;
use SebLucas\Cops\Input\RequestConfig;
use SebLucas\Cops\Middleware\AdminMiddleware;
use SebLucas\Cops\Output\DotPHPTemplate;
use SebLucas\Cops\Output\Format;
use SebLucas\Cops\Output\ImageResponse;
use SebLucas\Cops\Output\Response;
use SebLucas\Cops\Output\TwigTemplate;
use Exception;
use JsonException;
use Pdo\Sqlite;

/**
 * Summary of AdminHandler - @todo
 */
class AdminHandler extends BaseHandler
{
    public const HANDLER = "admin";
    public const PREFIX = "/admin";
    public const PARAMLIST = ["action"];

    protected string $templateDir = 'admin';
    /** @var array<string, string> */
    protected array $tooltips = [];

    public static function getRoutes()
    {
        return [
            "admin-clearcache" => ["/admin/clearcache", ["action" => "clearcache"]],
            "admin-config" => ["/admin/config", ["action" => "config"], ["GET", "POST"]],
            "admin-checkbooks" => ["/admin/checkbooks", ["action" => "checkbooks"]],
            "admin-action" => ["/admin/{action:.*}", [], ["GET", "POST"]],
            "admin" => ["/admin"],
        ];
    }

    public static function getMiddleware()
    {
        return [
            AdminMiddleware::class,
        ];
    }

    public function handle($request)
    {
        $response = new Response();

        $action = $request->get('action', 'none');
        switch ($action) {
            case 'none':
                return $this->handleAdmin($request, $response);
            case 'clearcache':
                return $this->handleClearCache($request, $response);
            case 'config':
                return $this->handleUpdateConfig($request, $response);
            case 'checkbooks':
                return $this->handleCheckBooks($request, $response);
            default:
                return $this->handleAction($request, $response);
        }
    }

    /**
     * Summary of handleAdmin
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function handleAdmin($request, $response)
    {
        $cachePath = ImageResponse::getCacheDirectory($request->getConfig());
        [$count, $size] = $this->getThumbnailCacheSize($cachePath);
        $size = $size > 0 ? sprintf('%.3f', $size / 1024 / 1024) : $size;
        $updated = $this->getUpdatedConfig();
        $writable = $this->isLocalConfigWritable();

        $actions = [];
        $description = 'Browse book files in other folders besides Calibre';
        $root = $this->config('browse_books_directory');
        if (empty($root)) {
            $description .= ' - set $config[\'cops_browse_books_directory\'] in config/local.php';
        } else {
            $description .= ': ' . htmlspecialchars($root);
        }
        $actions[] = [
            'url' => HtmlHandler::route('page-folder', ['path' => '0']),
            'title' => 'Browse Folders',
            'description' => $description,
        ];
        $actions[] = [
            'url' => TableHandler::route('tables'),
            'title' => 'View Tables',
            'description' => 'View tables in Calibre database',
        ];
        $actions[] = [
            'url' => TableHandler::route('editor'),
            'title' => 'Edit Tables (dev only)',
            'description' => 'Edit tables in Calibre database with Adminer Editor',
        ];
        $actions[] = [
            'url' => self::route('admin-clearcache'),
            'title' => 'Clear Thumbnail Cache',
            'description' => 'Directory ' . $cachePath . ' with ' . $count . ' files (' . $size . ' MB)',
        ];
        $cachePath = DotPHPTemplate::getCacheDirectory($request->getConfig());
        if (!empty($cachePath)) {
            [$count, $size] = $this->getDotPHPCacheSize($cachePath);
            $size = $size > 0 ? sprintf('%.3f', $size / 1024 / 1024) : $size;
            $actions[] = [
                'url' => self::route('admin-clearcache', ['cache' => 'dot']),
                'title' => 'Clear DoT PHP Template Cache',
                'description' => 'Directory ' . $cachePath . ' with ' . $count . ' files (' . $size . ' MB)',
            ];
        }
        $cachePath = TwigTemplate::getCacheDirectory($request->getConfig());
        if (!empty($cachePath)) {
            [$count, $size] = $this->getTwigCacheSize($cachePath);
            $size = $size > 0 ? sprintf('%.3f', $size / 1024 / 1024) : $size;
            $actions[] = [
                'url' => self::route('admin-clearcache', ['cache' => 'twig']),
                'title' => 'Clear Twig Template Cache',
                'description' => 'Directory ' . $cachePath . ' with ' . $count . ' files (' . $size . ' MB)',
            ];
        }
        $config_desc = 'with ' . count($updated) . ' modified config settings';
        if (!$writable) {
            $config_desc .= ' (read-only)';
        }
        $actions[] = [
            'url' => self::route('admin-config'),
            'title' => 'Edit Local Config (TODO)',
            'description' => $config_desc,
        ];
        $actions[] = [
            'url' => self::route('admin-checkbooks'),
            'title' => 'Check Books',
            'description' => 'Verify that all book files exist on disk.',
        ];
        $actions[] = [
            'url' => self::route('admin-action'),
            'title' => 'Admin Action',
            'description' => 'A placeholder for future actions.',
        ];

        $data = [
            'title' => 'Admin Features',
            'actions' => $actions,
            'link' => PageHandler::link(),
            'home' => 'Home',
        ];
        return $response->setContent($this->getContent($request, $data));
    }

    /**
     * Summary of handleClearCache
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function handleClearCache($request, $response)
    {
        $cache = $request->get('cache', '');
        $content = match ($cache) {
            'dot' => $this->clearDotPHPCache($request->getConfig()),
            'twig' => $this->clearTwigCache($request->getConfig()),
            default => $this->clearThumbnailCache($request->getConfig()),
        };
        $data = [
            'title' => 'Clear Cache',
            'content' => $content,
            'link' => self::route('admin'),
            'home' => 'Admin',
        ];
        return $response->setContent($this->getContent($request, $data));
    }

    /**
     * Summary of getThumbnailCacheSize
     * @param string $cachePath
     * @param bool $delete default false
     * @return array{0: int, 1: int}
     * @see \SebLucas\Cops\Output\ImageResponse::getCachePath()
     */
    public function getThumbnailCacheSize($cachePath, $delete = false)
    {
        if (empty($cachePath)) {
            return [0, 0];
        }
        $count = 0;
        $size = 0;
        // GLOB_BRACE is not available in Alpine Linux
        if (defined('\GLOB_BRACE')) {
            // cache/db-0/0/12/34567-89ab-cdef-0123-456789abcdef-...jpg
            foreach (glob($cachePath . 'db-*/?/??/*.{jpg,png}', \GLOB_BRACE) as $filePath) {
                if ($delete && unlink($filePath)) {
                    continue;
                }
                $count += 1;
                $size += filesize($filePath);
            }
        } else {
            foreach (glob($cachePath . 'db-*/?/??/*.jpg') as $filePath) {
                if ($delete && unlink($filePath)) {
                    continue;
                }
                $count += 1;
                $size += filesize($filePath);
            }
            foreach (glob($cachePath . 'db-*/?/??/*.png') as $filePath) {
                if ($delete && unlink($filePath)) {
                    continue;
                }
                $count += 1;
                $size += filesize($filePath);
            }
        }
        return [$count, $size];
    }

    /**
     * Summary of getDotPHPCacheSize
     * @param string $cachePath
     * @param bool $delete default false
     * @return array{0: int, 1: int}
     * @see \SebLucas\Cops\Output\DotPHPTemplate::buildCacheKey()
     */
    public function getDotPHPCacheSize($cachePath, $delete = false)
    {
        if (empty($cachePath)) {
            return [0, 0];
        }
        $count = 0;
        $size = 0;
        // cache/theme_prefix_name_01234567...php
        foreach (glob($cachePath . '*.php') as $filePath) {
            if ($delete && unlink($filePath)) {
                continue;
            }
            $count += 1;
            $size += filesize($filePath);
        }
        return [$count, $size];
    }

    /**
     * Summary of getTwigCacheSize
     * @param string $cachePath
     * @param bool $delete default false
     * @return array{0: int, 1: int}
     * @see \Twig\Cache\FilesystemCache::generateKey()
     */
    public function getTwigCacheSize($cachePath, $delete = false)
    {
        if (empty($cachePath)) {
            return [0, 0];
        }
        $count = 0;
        $size = 0;
        // cache/01/0123456789abcdef...php
        foreach (glob($cachePath . '??/*.php') as $filePath) {
            if ($delete && unlink($filePath)) {
                continue;
            }
            $count += 1;
            $size += filesize($filePath);
        }
        return [$count, $size];
    }

    /**
     * Summary of clearThumbnailCache
     * @param RequestConfig $config
     * @return string
     */
    public function clearThumbnailCache($config)
    {
        $cachePath = ImageResponse::getCacheDirectory($config);
        [$count, $size] = $this->getThumbnailCacheSize($cachePath, true);
        if (empty($cachePath)) {
            $content = 'Clear Thumbnail Cache - no cache directory';
        } elseif ($count < 0) {
            $content = 'Clear Thumbnail Cache - invalid cache directory';
        } else {
            $size = $size > 0 ? sprintf('%.3f', $size / 1024 / 1024) : $size;
            $content = 'Clear Thumbnail Cache - DONE with ' . $count . ' files (' . $size . ' MB)';
        }
        return $content;
    }

    /**
     * Summary of clearDotPHPCache
     * @param RequestConfig $config
     * @return string
     */
    public function clearDotPHPCache($config)
    {
        $cachePath = DotPHPTemplate::getCacheDirectory($config);
        [$count, $size] = $this->getDotPHPCacheSize($cachePath, true);
        if (empty($cachePath)) {
            $content = 'Clear DoT PHP Template Cache - no cache directory';
        } elseif ($count < 0) {
            $content = 'Clear DoT PHP Template Cache - invalid cache directory';
        } else {
            $size = $size > 0 ? sprintf('%.3f', $size / 1024 / 1024) : $size;
            $content = 'Clear DoT PHP Template Cache - DONE with ' . $count . ' files (' . $size . ' MB)';
        }
        return $content;
    }

    /**
     * Summary of clearTwigCache
     * @param RequestConfig $config
     * @return string
     */
    public function clearTwigCache($config)
    {
        $cachePath = TwigTemplate::getCacheDirectory($config);
        [$count, $size] = $this->getTwigCacheSize($cachePath, true);
        if (empty($cachePath)) {
            $content = 'Clear Twig Template Cache - no cache directory';
        } elseif ($count < 0) {
            $content = 'Clear Twig Template Cache - invalid cache directory';
        } else {
            $size = $size > 0 ? sprintf('%.3f', $size / 1024 / 1024) : $size;
            $content = 'Clear Twig Template Cache - DONE with ' . $count . ' files (' . $size . ' MB)';
        }
        return $content;
    }

    /**
     * Summary of handleUpdateConfig
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function handleUpdateConfig($request, $response)
    {
        $posted = [];
        if ($request->method() == "POST" && !empty($request->postParams)) {
            $posted = $request->postParams;
        }
        $changes = [];
        $errors = 0;
        $default = Config::getDefaultConfig();
        $local = $this->getUpdatedConfig(Config::getLocalConfig(), $default);
        foreach ($posted as $key => $value) {
            if (!array_key_exists($key, $default)) {
                continue;
            }
            if (is_bool($default[$key])) {
                $value = in_array($value, ["on", "1", "true"]);
            } elseif (!is_string($default[$key])) {
                if ($value === "") {
                    $value = $default[$key];
                } else {
                    try {
                        $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
                    } catch (JsonException) {
                        $errors += 1;
                        $changes[$key] = '<span style="color: red;">Invalid JSON value!</span>';
                        $value = $local[$key] ?? $default[$key];
                        // send error here
                    }
                }
            }
            // skip unchanged others
            if ($value === $default[$key] && !array_key_exists($key, $local)) {
                continue;
            }
            if (!array_key_exists($key, $local) || $value !== $local[$key]) {
                $changes[$key] = 'Value updated.';
            }
            // update local values based on posted
            $local[$key] = $value;
        }
        $original = [];
        $updated = [];
        foreach ($local as $key => $value) {
            if (array_key_exists($key, $default) && $default[$key] === $value) {
                $original[$key] = $value;
            } else {
                $updated[$key] = $value;
            }
        }
        $others = array_filter($default, fn($key) => !array_key_exists($key, $updated) && !array_key_exists($key, $original), ARRAY_FILTER_USE_KEY);
        ksort($updated);
        ksort($original);
        ksort($others);

        $writable = $this->isLocalConfigWritable();
        if ($writable && !$errors && !empty($changes)) {
            $this->saveLocalConfig($updated);
        }

        $data = [
            'title' => 'Edit Local Config',
            'writable' => $writable,
            'errors' => $errors,
            'changes' => $changes,
            'updated' => $updated,
            'original' => $original,
            'others' => $others,
            'default' => $default,
            'tooltips' => $this->getTooltips(),
            'files' => Config::listLocalConfigFiles(),
            'link' => self::route('admin'),
            'home' => 'Admin',
        ];
        return $response->setContent($this->getContent($request, $data, 'config.html'));
    }

    /**
     * Summary of getLocalConfigPath
     * @return string
     */
    protected function getLocalConfigPath()
    {
        return dirname(__DIR__, 2) . '/config/local.php';
    }

    /**
     * Summary of isLocalConfigWritable
     * @return bool
     */
    protected function isLocalConfigWritable()
    {
        $filepath = $this->getLocalConfigPath();
        if (!file_exists($filepath) || !is_writable($filepath)) {
            return false;
        }
        return true;
    }

    /**
     * Summary of getUpdatedConfig
     * @param ?array<string, mixed> $local
     * @param ?array<string, mixed> $default
     * @return array<string, mixed>
     */
    protected function getUpdatedConfig($local = null, $default = null)
    {
        $local ??= Config::getLocalConfig();
        $default ??= Config::getDefaultConfig();
        $updated = [];
        foreach ($local as $key => $value) {
            if (!array_key_exists($key, $default) || $default[$key] !== $value) {
                $updated[$key] = $value;
            }
        }
        return $updated;
    }

    /**
     * Summary of saveLocalConfig
     * @param array<string, mixed> $updated
     * @return void
     */
    protected function saveLocalConfig($updated)
    {
        $output = '';
        foreach ($updated as $key => $value) {
            $title = $this->getTooltip($key);
            if (!empty($title)) {
                $output .= "/*\n * ";
                $output .= str_replace("\n", "\n * ", trim($title));
                $output .= "\n */\n";
            }
            $output .= "\$config['$key'] = " . Format::export($value) . ";\n\n";
        }
        $filepath = $this->getLocalConfigPath();
        $header = $this->getConfigHeader();
        file_put_contents($filepath, $header . $output);
    }

    /**
     * Summary of getConfigHeader
     * @return string
     */
    protected function getConfigHeader()
    {
        return '<?php

if (!isset($config)) {
    $config = [];
}

/*
 ***************************************************
 * Please read config/default.php for all possible
 * configuration items
 * For changes in config/default.php see CHANGELOG.md
 ***************************************************
 */

';
    }

    /**
     * Summary of getTooltip
     * @param string $key
     * @return string
     */
    protected function getTooltip($key)
    {
        if (empty($this->tooltips)) {
            $this->getTooltips();
        }
        return $this->tooltips[$key] ?? '';
    }

    /**
     * Summary of getTooltips
     * @return array<string, string>
     */
    protected function getTooltips()
    {
        if (empty($this->tooltips)) {
            require dirname(__DIR__, 2) . '/config/tooltips.php';  // NOSONAR
            /** @var array<string, string> $tooltips */
            $this->tooltips = $tooltips;
        }
        return $this->tooltips;
    }

    /**
     * Summary of handleCheckBooks
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function handleCheckBooks($request, $response)
    {
        $i = 0;
        $dbContext = new DatabaseContext($i, $this->getConfig());
        $content = '<strong>Missing Books:</strong><ul>';
        foreach ($dbContext->getDbList() as $name => $database) {
            $dbContext->setDatabase($i);
            $content .= "<li>Database $i: $name $database\n<ul>\n";
            try {
                $db = new Sqlite('sqlite:' . $dbContext->getDbFileName());
                $result = $db->prepare('select books.path || "/" || data.name || "." || lower (data.format) as fullpath from data join books on data.book = books.id order by fullpath');
                $result->execute();
                $dbDirectory = $dbContext->getDbDirectory();
                while ($post = $result->fetchObject()) {
                    if (!is_file($dbDirectory . $post->fullpath)) {
                        $content .= '<li>' . $dbDirectory . $post->fullpath . '</li>';
                    }
                }
            } catch (Exception $e) {
                $content .= '<li>' . $name . ' Exception detail : ' . $e . '</li>';
            }
            $content .= '</ul></li>';
            $i++;
        }
        $content .= '</ul>';
        $data = [
            'title' => 'Check Books',
            'content' => $content,
            'link' => self::route('admin'),
            'home' => 'Admin',
        ];
        return $response->setContent($this->getContent($request, $data));
    }

    /**
     * Summary of handleAction
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function handleAction($request, $response)
    {
        $data = [
            'title' => 'Admin Action',
            'content' => 'Admin Action - TODO',
            'link' => self::route('admin'),
            'home' => 'Admin',
        ];
        return $response->setContent($this->getContent($request, $data));
    }

    /**
     * Summary of getContent
     * @param Request $request
     * @param array<string, mixed> $data
     * @param string $name = index.html
     * @return string
     */
    public function getContent($request, $data, $name = 'index.html')
    {
        // set cookie param template to 'admin' here
        $request->cookieParams['template'] = basename($this->templateDir);
        $template = new TwigTemplate($request);
        $twig = $template->getTwigEnvironment($this->config('templates_directory') . $this->templateDir);
        $getTypeFunction = new \Twig\TwigFunction('get_type', function ($value) {
            if (is_iterable($value)) {
                return 'array';
            }
            return gettype($value);
        });
        $twig->addFunction($getTypeFunction);
        return $twig->render($name, ['it' => $data]);
    }
}
