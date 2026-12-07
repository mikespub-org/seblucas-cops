<?php

/**
 * COPS (Calibre OPDS PHP Server) test file
 *
 * @license    GPL v2 or later (https://www.gnu.org/licenses/gpl.html)
 * @author     Sébastien Lucas <sebastien@slucas.fr>
 * @author     mikespub
 */

namespace SebLucas\Cops\Tests\Handlers;

require_once dirname(__DIR__, 2) . '/config/test.php';
use PHPUnit\Framework\TestCase;
use SebLucas\Cops\Database\Database;
use SebLucas\Cops\Framework\Framework;
use SebLucas\Cops\Framework\RequestContext;
use SebLucas\Cops\Handlers\HandlerManager;
use SebLucas\Cops\Handlers\TestHandler;
use SebLucas\Cops\Input\Config;
use SebLucas\Cops\Input\Request;

class FetchHandlerTest extends TestCase
{
    protected static string $kepubifyPath = '/usr/local/bin/kepubify';

    /** @var array<string, int> */
    protected static $expectedSize = [
        'cover' => 200128,
        'thumb' => 15349,
        'original' => 1598906,
        'updated' => 1047437,
        'kepubify' => 1608245,
        'allinone' => 1055260,
        'file' => 12,
        'zipped' => 368,
    ];
    /** @var class-string */
    private static $handler = TestHandler::class;
    private static HandlerManager $manager;
    private static RequestContext $context;

    public static function setUpBeforeClass(): void
    {
        Config::set('calibre_directory', dirname(__DIR__) . "/BaseWithSomeBooks/");
        Database::clearDb();
        $framework = Framework::getInstance();
        self::$manager = $framework->getHandlerManager();
        self::$context = $framework->getContext();
    }

    public function testCover(): void
    {
        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['id' => 17], self::$handler);
        $handler = self::$manager->createHandler('fetch', self::$context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        $expected = self::$expectedSize['cover'];
        $this->assertEquals(0, count($headers));
        $this->assertEquals($expected, strlen($output));
    }

    public function testThumb(): void
    {
        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['id' => 17, 'thumb' => 'html'], self::$handler);
        $handler = self::$manager->createHandler('fetch', self::$context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        $expected = self::$expectedSize['thumb'];
        $this->assertEquals(0, count($headers));
        $this->assertEquals($expected, strlen($output));
    }

    public function testView(): void
    {
        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['data' => 20, 'type' => 'epub', 'view' => 1], self::$handler);
        $handler = self::$manager->createHandler('fetch', self::$context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        $expected = self::$expectedSize['original'];
        $this->assertEquals(0, count($headers));
        $this->assertEquals($expected, strlen($output));
    }

    public function testFetch(): void
    {
        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['data' => 20, 'type' => 'epub'], self::$handler);
        $handler = self::$manager->createHandler('fetch', self::$context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        $expected = self::$expectedSize['original'];
        $this->assertEquals(0, count($headers));
        $this->assertEquals($expected, strlen($output));
        //file_put_contents(__DIR__ . '/file.original.epub', $output);
    }

    public function testUpdated(): void
    {
        Config::set('update_epub-metadata', '1');

        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['data' => 20, 'type' => 'epub'], self::$handler);
        $request->locale = 'en';
        $handler = self::$manager->createHandler('fetch', self::$context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        $expected = self::$expectedSize['updated'];
        $this->assertEquals(0, count($headers));
        $this->assertEquals($expected, strlen($output));
        //file_put_contents(__DIR__ . '/file.updated.epub', $output);

        Config::set('update_epub-metadata', '0');
    }

    public function testKepubify(): void
    {
        Config::set('provide_kepub', '1');
        Config::set('kepubify_path', self::$kepubifyPath);
        $server = ['HTTP_USER_AGENT' => "Kobo"];

        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['data' => 20, 'type' => 'epub'], self::$handler, $server);
        $handler = self::$manager->createHandler('fetch', self::$context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        $expected = self::$expectedSize['kepubify'];
        $this->assertEquals(0, count($headers));
        $this->assertEquals($expected, strlen($output));
        //file_put_contents(__DIR__ . '/file.kepubify.epub', $output);

        Config::set('kepubify_path', '');
        Config::set('provide_kepub', '0');
    }

    public function testAllInOne(): void
    {
        Config::set('update_epub-metadata', '1');
        Config::set('provide_kepub', '1');
        Config::set('kepubify_path', self::$kepubifyPath);
        $server = ['HTTP_USER_AGENT' => "Kobo"];

        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['data' => 20, 'type' => 'epub'], self::$handler, $server);
        $handler = self::$manager->createHandler('fetch', self::$context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        $expected = self::$expectedSize['allinone'];
        $this->assertEquals(0, count($headers));
        $this->assertEquals($expected, strlen($output));
        //file_put_contents(__DIR__ . '/file.allinone.epub', $output);

        Config::set('kepubify_path', '');
        Config::set('provide_kepub', '0');
        Config::set('update_epub-metadata', '0');
    }

    public function testFile(): void
    {
        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['id' => 17, 'file' => 'hello.txt'], self::$handler);
        $handler = self::$manager->createHandler('fetch', self::$context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        $expected = self::$expectedSize['file'];
        $this->assertEquals(0, count($headers));
        $this->assertEquals($expected, strlen($output));
    }

    public function testZipped(): void
    {
        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['id' => 17, 'file' => 'zipped'], self::$handler);
        $handler = self::$manager->createHandler('fetch', self::$context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        $expected = self::$expectedSize['zipped'];
        $this->assertEquals(0, count($headers));
        $this->assertEquals($expected, strlen($output));
    }

    public function testFetchProtect(): void
    {
        Config::set('fetch_protect', 1);
        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['data' => 20, 'type' => 'epub'], self::$handler);
        $handler = self::$manager->createHandler('fetch', self::$context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        Config::set('fetch_protect', 0);

        // check that we don't have access without connected session
        $this->assertStringContainsString('<h1>Not Found</h1>', $output);
        $this->assertStringContainsString('<p>COPS: Please connect via web or feed first</p>', $output);
    }

    public function testFetchProtectWithSession(): void
    {
        Config::set('fetch_protect', 1);
        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['page' => 'book', 'id' => '2'], self::$handler);
        $handler = self::$manager->createHandler('html', self::$context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        $this->assertStringContainsString('<title>COPS</title>', $output);

        // check that we have a session connected
        $expected = 0;
        $session = $request->getSession();
        $this->assertEquals($expected, $session->get('connected'));

        // set the session in the framework context - @todo replace with Framework
        $framework = Framework::getInstance();
        $context = $framework->getContext();
        $context->setSession($session);

        // set request handler to 'TestHandler' class to override output buffer check in handler
        $request = Request::build(['data' => 20, 'type' => 'epub'], self::$handler);
        $manager = $framework->getHandlerManager();
        $handler = $manager->createHandler('fetch', $context);

        ob_start();
        $response = $handler->handle($request);
        $response->send();
        $headers = headers_list();
        $output = ob_get_clean();

        Config::set('fetch_protect', 0);

        // check that we have access with a connected session
        $expected = self::$expectedSize['original'];
        $this->assertEquals(0, count($headers));
        $this->assertEquals($expected, strlen($output));
    }
}
