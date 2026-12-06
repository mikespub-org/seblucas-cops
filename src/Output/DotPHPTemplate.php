<?php

/**
 * COPS (Calibre OPDS PHP Server) class file
 *
 * @license    GPL v2 or later (https://www.gnu.org/licenses/gpl.html)
 * @author     Sébastien Lucas <sebastien@slucas.fr>
 * @author     mikespub
 */

namespace SebLucas\Cops\Output;

use SebLucas\Cops\Input\Config;
use SebLucas\Cops\Input\Request;
use SebLucas\Cops\Input\RequestConfig;
use SebLucas\Template\doT;

/**
 * Use doT-php template engine
 * @see resources/dot-php
 */
class DotPHPTemplate extends BaseRenderer
{
    /** @var string */
    protected $theme = 'default';
    /** @var bool */
    protected $serverSide = false;

    /**
     * Summary of setRequest
     * @param Request $request
     * @return void
     */
    public function setRequest($request)
    {
        parent::setRequest($request);
        $this->theme = $request->template();
        $this->serverSide = $request->render() ? true : false;
    }

    /**
     * Get the configured doT cache directory, or empty string if disabled
     * @param ?RequestConfig $config
     */
    public static function getCacheDirectory($config = null): string
    {
        $cacheDir = (string) Config::getFrom($config, 'dot_cache_directory', '');
        if ('1' === $cacheDir) {
            $cacheDir = sys_get_temp_dir() . '/cops-cache/dot/';
            if (!is_dir($cacheDir) && !mkdir($cacheDir, 0o755, true)) {
                return '';
            }
        }
        return trim($cacheDir);
    }

    /**
     * Load a compiled doT template from cache, or compile (and cache if enabled)
     * @param string $cacheKey
     * @param string $templateFile
     * @param array<string, string> $partialFiles
     * @return \Closure|false
     */
    protected function loadOrCompileTemplate(string $cacheKey, string $templateFile, array $partialFiles = [])
    {
        $dot = $this->resolveTemplate($cacheKey, $templateFile, $partialFiles);
        if ($dot instanceof \Closure) {
            return static fn($it) => doT::runSafe(static fn() => $dot($it));
        }
        return $dot;
    }

    /**
     * Resolve compiled template closure from cache or compile fresh
     * @param string $cacheKey
     * @param string $templateFile
     * @param array<string, string> $partialFiles
     * @return \Closure|false
     */
    protected function resolveTemplate(string $cacheKey, string $templateFile, array $partialFiles = [])
    {
        $cacheDir = self::getCacheDirectory($this->getConfig());
        $cacheFile = $cacheDir !== '' ? rtrim($cacheDir, '/') . '/' . $cacheKey . '.php' : '';

        if ($cacheFile !== '') {
            $latestMtime = @filemtime($templateFile) ?: 0;
            foreach ($partialFiles as $partialFile) {
                $mtime = @filemtime($partialFile) ?: 0;
                if ($mtime > $latestMtime) {
                    $latestMtime = $mtime;
                }
            }
            if (is_file($cacheFile) && (@filemtime($cacheFile) ?: 0) >= $latestMtime) {
                $dot = require $cacheFile;  // NOSONAR
                if ($dot instanceof \Closure) {
                    return $dot;
                }
            }
        }

        $content = file_get_contents($templateFile);
        $def = [];
        foreach ($partialFiles as $key => $partialFile) {
            $def[$key] = file_get_contents($partialFile);
        }
        $def = empty($def) ? null : $def;

        $template = new doT();
        if ($cacheFile !== '' && $template->save($cacheFile, $content, $def)) {
            $dot = require $cacheFile;  // NOSONAR
            if ($dot instanceof \Closure) {
                return $dot;
            }
        }

        return $template->template($content, $def);
    }

    /**
     * Build a safe cache key for a template file
     */
    protected function buildCacheKey(string $templateFile, string $prefix = ''): string
    {
        $safeTheme = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $this->theme);
        $safeName = preg_replace('/[^a-zA-Z0-9_.-]/', '_', basename($templateFile, '.html'));
        return $safeTheme . '_' . $prefix . $safeName . '_' . substr(md5($templateFile), 0, 8);
    }

    /**
     * Summary of getDotTemplate
     * @param string $templateFile
     * @return \Closure
     */
    public function getDotTemplate($templateFile)
    {
        // production mode was required here for issue seblucas/cops#392
        //error_reporting(E_ALL & ~E_DEPRECATED);
        return $this->loadOrCompileTemplate($this->buildCacheKey($templateFile), $templateFile);
    }

    /**
     * Summary of serverSide
     * @param ?array<mixed> $data
     * @param string $name = page.html
     * @return bool|string|null
     */
    public function serverSide($data, $name = 'page.html')
    {
        if (empty($data)) {
            return null;
        }

        $themeDir = $this->config('templates_directory') . $this->theme . '/';
        $partialFiles = [
            'bookdetail' => $themeDir . 'bookdetail.html',
            'header' => $themeDir . 'header.html',
            'footer' => $themeDir . 'footer.html',
            'main' => $themeDir . 'main.html',
        ];
        $templateFile = $themeDir . $name;

        $dot = $this->loadOrCompileTemplate($this->buildCacheKey($templateFile, 'serverside_'), $templateFile, $partialFiles);
        // If there is a syntax error in the function created
        // $dot will be equal to FALSE
        if (!$dot) {
            return false;
        }
        // Execute the template
        return $dot($data);
    }

    /**
     * Summary of renderPage
     * @param array<string, mixed> $data
     * @param string $name = file.html
     * @return string
     */
    public function renderPage($data, $name = 'file.html')
    {
        $themeDir = $this->config('templates_directory') . $this->theme . '/';
        $dot = $this->getDotTemplate($themeDir . $name);
        if ($this->serverSide) {
            // Get the page data
            $json = new JsonRenderer();
            $page_it = $json->getJson($this->request, true);
            if ($data['title'] != $page_it['title']) {
                $data['title'] .= ' - ' . $page_it['title'];
            }
            // insert 'page.html' template with data here
            $output = $dot($data);
            $output .= "<body>\n";
            $output .= $this->serverSide($page_it);
            $output .= "</body>\n</html>\n";
            return $output;
        }
        $output = $dot($data);
        $output .= "<body>\n</body>\n</html>\n";
        return $output;
    }
}
