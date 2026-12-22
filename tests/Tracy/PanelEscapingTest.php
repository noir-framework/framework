<?php

declare(strict_types=1);

namespace Noirapi\Tests\Tracy;

use Noirapi\Helpers\Curl;
use Noirapi\Lib\PDO\PDO;
use Noirapi\Lib\Request;
use Noirapi\Lib\Response;
use Noirapi\Lib\Tracy\CurlBarPanel;
use Noirapi\Lib\Tracy\DebugLog;
use Noirapi\Lib\Tracy\GenericPanel;
use Noirapi\Lib\Tracy\PDOBarPanel;
use Noirapi\Lib\Tracy\SessionPanel;
use Noirapi\Lib\Tracy\SystemBarPanel;
use Noirapi\Lib\View;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;

/**
 * What the panels show comes from requests, databases and other servers: never as HTML.
 */
final class PanelEscapingTest extends TestCase
{
    private const string TAG = '\'"><img src=x onerror=alert(1)>';

    #[Before]
    public function logging(): void
    {
        DebugLog::$enabled = true;
    }

    #[After]
    public function reset(): void
    {
        DebugLog::$enabled = false;
    }

    private static function assertEscaped(string $html): void
    {
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringNotContainsString('\'"&gt;', $html, 'quotes too: values are in attributes');
    }

    public function testGenericPanel(): void
    {
        self::assertEscaped(new GenericPanel('url', ['ref' => self::TAG])->getPanel());
        self::assertEscaped(new GenericPanel('cookies', [self::TAG => ['a' => 'b']])->getPanel());
        self::assertEscaped(new GenericPanel(self::TAG, [])->getTab());
    }

    public function testSessionPanel(): void
    {
        $html = new SessionPanel(['name' => self::TAG, 'on' => true, 'user' => ['id' => 5]], PHP_SESSION_ACTIVE)->getPanel();

        self::assertEscaped($html);
        self::assertStringContainsString('>true</span>', $html);
        self::assertEscaped(new SessionPanel(['a' => [self::TAG => 1]], PHP_SESSION_ACTIVE)->getPanel());
    }

    public function testPdoPanel(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->query('SELECT \'<img src=x onerror=alert(1)>\'');

        self::assertEscaped(new PDOBarPanel(['sqlite' => $pdo])->getPanel());
    }

    public function testCurlPanel(): void
    {
        $curl = new Curl();
        $curl->addLog('GET https://a.test/' . self::TAG, '200', 1.0, ['q' => self::TAG], self::TAG);
        $curl->addLog('GET https://a.test/', '200', 1.0, [], ['name' => self::TAG]);

        self::assertEscaped(new CurlBarPanel()->getPanel());
    }

    public function testSystemPanel(): void
    {
        $server = ['REQUEST_METHOD' => self::TAG, 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '192.0.2.1'];
        $request = Request::fromGlobals($server, [], [], [], []);
        $request->controller = 'Items';
        $request->function = 'show';

        self::assertEscaped(strtolower(new SystemBarPanel(new View($request, new Response()))->getTab()));
    }
}
