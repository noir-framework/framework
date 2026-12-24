<?php

declare(strict_types=1);

namespace Noirapi\Tests;

use FastRoute\RouteCollector;
use Noirapi\Config;
use Noirapi\Lib\Http\TrustedProxies;
use Noirapi\Lib\Response;
use Noirapi\Lib\Route;
use Noirapi\Tests\Support\FakeAppRoute;
use Noirapi\Tests\Support\TestController;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;

final class RouteTest extends TestCase
{
    #[Before]
    public function routes(): void
    {
        $_SESSION = [];
        Config::set('trusted_proxies', null);
        FakeAppRoute::$dispatched = [];
        FakeAppRoute::$routes = static function (RouteCollector $routes): void {
            $routes->get('/items/{id}', [TestController::class, 'show']);
            $routes->get('/files/{path:.+}', [TestController::class, 'path']);
            $routes->get('/missing', [TestController::class, 'missing']);
            $routes->post('/rest', [TestController::class, 'rest']);
            $routes->get('/login', [TestController::class, 'login']);
            $routes->get('/teapot-html', [TestController::class, 'teapotHtml']);
            $routes->get('/file-then-error', [TestController::class, 'fileThenError']);
            $routes->get('/login-code/{code}', [TestController::class, 'loginCode']);
            $routes->get('/teapot', [TestController::class, 'teapot']);
            $routes->get('/color/{color}', [TestController::class, 'color']);
            $routes->get('/priority/{priority}', [TestController::class, 'priority']);
        };
    }

    #[After]
    public function reset(): void
    {
        FakeAppRoute::$routes = null;
        Config::set('languages', null);
        Config::set('default_language', null);
        Config::set('trusted_hosts', null);
        $_SESSION = [];
    }

    /**
     * @param array<string, mixed> $get
     */
    private static function serve(string $method, string $uri, array $get = []): Response
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_HOST' => 'app.test',
        ];

        return Route::fromGlobals($server, $get, [], [], [])->serve();
    }

    public function testDispatchesWithRouteArguments(): void
    {
        $response = self::serve('GET', '/items/42?x=1');

        self::assertSame(200, $response->getStatus());
        self::assertSame('id=42', $response->getBody());
        self::assertSame([['GET', '/items/42']], FakeAppRoute::$dispatched);
    }

    public function testPathIsDecodedExactlyOnce(): void
    {
        self::assertSame('a%20b', self::serve('GET', '/files/a%2520b')->getBody());
        self::assertSame('a b/c', self::serve('GET', '/files/a%20b%2Fc')->getBody());
    }

    /**
     * Taken out, `/admin%01` would pass a web server's rule for `/admin` and still be served as it.
     */
    public function testControlCharactersInThePathAreRefused(): void
    {
        self::assertSame(404, self::serve('GET', '/files/a%00b')->getStatus());
        self::assertSame(404, self::serve('GET', '/items/42%0A')->getStatus());
    }

    public function testAnExceptionMessageIsNotHtml(): void
    {
        self::assertSame('no &lt;b&gt;tea&lt;/b&gt;', self::serve('GET', '/teapot-html')->getBody());
    }

    /**
     * A refusal after sendFile() must not carry the file.
     */
    public function testAnErrorDropsTheFile(): void
    {
        $refused = self::serve('GET', '/file-then-error');

        self::assertSame(403, $refused->getStatus());
        self::assertNull($refused->getBodyFile());
        self::assertArrayNotHasKey('Content-Length', $refused->getHeaders());
    }

    public function testAMalformedHostIsRefused(): void
    {
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/items/1', 'HTTP_HOST' => 'evil.test#.app.test'];

        self::assertSame(400, Route::fromGlobals($server, [], [], [], [])->serve()->getStatus());
    }

    public function testNotFoundAndMethodNotAllowed(): void
    {
        $notFound = self::serve('GET', '/nowhere');
        self::assertSame(404, $notFound->getStatus());
        self::assertSame('404 Not found', $notFound->getBody());

        self::assertSame(405, self::serve('GET', '/rest')->getStatus());
    }

    public function testExceptionMapping(): void
    {
        $missing = self::serve('GET', '/missing');
        self::assertSame(404, $missing->getStatus());
        self::assertSame('gone', $missing->getBody());

        $rest = self::serve('POST', '/rest');
        self::assertSame(422, $rest->getStatus());
        self::assertSame(Response::TYPE_JSON, $rest->getContentType());
        self::assertSame('bad input', $rest->getBody());

        $login = self::serve('GET', '/login');
        self::assertSame(302, $login->getStatus());
        self::assertSame('/login', $login->getLocation());

        $ajax = self::serve('GET', '/login-code/403');
        self::assertSame(403, $ajax->getStatus());
        self::assertSame(['forward' => '/login'], $ajax->getRawBody());

        // No code (0) used to be sent as status 0; a non-redirect code is a 302, a redirect code is kept.
        $noCode = self::serve('GET', '/login-code/none');
        self::assertSame(302, $noCode->getStatus());
        self::assertSame('/login', $noCode->getLocation());
        self::assertSame(303, self::serve('GET', '/login-code/303')->getStatus());

        $teapot = self::serve('GET', '/teapot');
        self::assertSame(418, $teapot->getStatus());
        self::assertSame('teapot', $teapot->getBody());
    }

    public function testAutoWiresBackedEnums(): void
    {
        self::assertSame('red', self::serve('GET', '/color/red')->getBody());

        // 302 by default since 2.2.0: a 301 is cached by the browser, so the URL kept redirecting.
        $unknown = self::serve('GET', '/color/green');
        self::assertSame(302, $unknown->getStatus());
        self::assertSame('/', $unknown->getLocation());
        self::assertSame('Not Found', $_SESSION['message']->message);
    }

    public function testLanguagePrefixIsStripped(): void
    {
        Config::set('languages', ['en' => 'English', 'bg' => 'Български']);

        self::assertSame('id=7', self::serve('GET', '/bg/items/7')->getBody());
        self::assertSame([['GET', '/items/7']], FakeAppRoute::$dispatched);
    }

    public function testLanguageRedirectKeepsEncoding(): void
    {
        Config::set('languages', ['en' => 'English', 'bg' => 'Български']);
        Config::set('default_language', 'bg');

        $response = self::serve('GET', '/files/a%20b?x=1', ['x' => '1']);

        self::assertSame(307, $response->getStatus());
        self::assertSame('/bg/files/a%20b?x=1', $response->getLocation());
        self::assertSame([], FakeAppRoute::$dispatched);
    }

    public function testClientIpComesFromTrustedProxies(): void
    {
        Config::set('trusted_proxies', ['10.0.0.0/8']);

        $route = Route::fromGlobals([
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
        ], [], [], [], []);

        self::assertSame('1.2.3.4', $route->getRequest()->clientIp);
        self::assertTrue(TrustedProxies::fromConfig()->isTrusted('10.0.0.1'));
    }

    public function testAutoWiresAnIntBackedEnum(): void
    {
        self::assertSame('High', self::serve('GET', '/priority/5')->getBody());
        self::assertSame(302, self::serve('GET', '/priority/7')->getStatus());
        self::assertSame(302, self::serve('GET', '/priority/high')->getStatus());
    }

    public function testLanguageRedirectNeedsALanguage(): void
    {
        Config::set('languages', ['bg' => 'Български', 'de' => 'Deutsch']);
        self::assertSame('/bg/x', self::serve('GET', '/x')->getLocation(), 'en is not configured');

        Config::set('default_language', 'fr');
        self::assertSame('/bg/x', self::serve('GET', '/x')->getLocation());

        Config::set('default_language', 'de');
        self::assertSame('/de/x', self::serve('GET', '/x')->getLocation());
    }

    public function testUntrustedHostIsRefused(): void
    {
        self::assertSame(200, self::serve('GET', '/items/1')->getStatus(), 'no list allows every host');

        Config::set('trusted_hosts', ['example.com']);
        $refused = self::serve('GET', '/items/1');
        self::assertSame(400, $refused->getStatus());
        self::assertSame('Unknown host', $refused->getBody());

        Config::set('trusted_hosts', ['example.com', 'app.test']);
        self::assertSame(200, self::serve('GET', '/items/1')->getStatus());
    }
}
