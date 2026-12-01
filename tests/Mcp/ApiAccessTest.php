<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use LogicException;
use Noirapi\Lib\Mcp\Http\OAuthController;
use Noirapi\Lib\Mcp\OAuth\Bearer;
use Noirapi\Lib\Mcp\OAuth\BearerError;
use Noirapi\Lib\Mcp\OAuth\OAuthServer;
use Noirapi\Lib\Mcp\Routes;
use Noirapi\Lib\Response;
use Noirapi\Lib\Route;
use Noirapi\Tests\Support\FakeAppRoute;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function FastRoute\simpleDispatcher;

/**
 * A project's own API behind the authorization server: the bearer guard of its routes (OAuthServer::bearer(), answered
 * by Route with the RFC 6750 challenge), and an authorization server without MCP (Routes::oauth(), the config's
 * `oauth.application`).
 */
#[CoversClass(OAuthServer::class)]
#[CoversClass(Bearer::class)]
#[CoversClass(BearerError::class)]
#[CoversClass(Routes::class)]
final class ApiAccessTest extends TestCase
{
    use SignsIn;

    #[Override]
    protected function setUp(): void
    {
        $this->useApplication();
    }

    #[Override]
    protected function tearDown(): void
    {
        OAuthServer::use(null);
        FakeAppRoute::$routes = null;
    }

    public function testTheBearerGuard(): void
    {
        [$client, $both] = $this->signIn([self::MCP, self::API]);
        [, $mcpOnly] = $this->signIn([self::MCP]);
        FakeAppRoute::$routes = static function (RouteCollector $routes): void {
            $routes->get('/api/me', [ApiController::class, 'profile']);
            $routes->get('/api/extra', [ApiController::class, 'extra']);
        };

        $profile = self::serve('/api/me', $both['access_token']);
        self::assertSame(200, $profile->getStatus(), $profile->getBody());
        self::assertSame(['subject' => '1', 'client' => $client, 'account' => 1], $profile->getRawBody());

        $none = self::serve('/api/me');
        self::assertSame(401, $none->getStatus());
        self::assertSame(Response::TYPE_JSON, $none->getContentType());
        self::assertSame('invalid_token', json_decode($none->getBody(), true)['error'] ?? null);
        self::assertSame(
            'Bearer resource_metadata="https://app.test/.well-known/oauth-protected-resource/api"',
            $none->getHeaders()['WWW-Authenticate'] ?? null
        );
        self::assertSame('no-store', $none->getHeaders()['Cache-Control'] ?? null);

        foreach ([$mcpOnly['access_token'], str_repeat('0', 64)] as $token) {
            $refused = self::serve('/api/me', $token);
            self::assertSame(401, $refused->getStatus());
            self::assertStringEndsWith(', error="invalid_token"', $refused->getHeaders()['WWW-Authenticate'] ?? '');
        }

        $scope = self::serve('/api/extra', $both['access_token']);
        self::assertSame(403, $scope->getStatus());
        self::assertSame('insufficient_scope', json_decode($scope->getBody(), true)['error'] ?? null);
        self::assertStringStartsWith(
            'Bearer error="insufficient_scope", scope="extra"',
            $scope->getHeaders()['WWW-Authenticate'] ?? ''
        );

        [, $other] = $this->signIn([self::API], '2');
        self::assertSame(401, self::serve('/api/me', $other['access_token'])->getStatus(), 'an account no longer allowed');

        $this->expectException(LogicException::class);
        OAuthServer::bearer($this->request, 'other');
    }

    public function testWithoutMcp(): void
    {
        $api = new TestApplication(['api' => '/api'], '');
        $dispatcher = simpleDispatcher(static function (RouteCollector $routes) use ($api): void {
            Routes::oauth($routes, $api);
        });
        self::assertSame($api, OAuthServer::application());

        $metadata = [OAuthController::class, 'protectedResource'];
        self::assertSame([Dispatcher::FOUND, $metadata, ['resource' => 'api']], $dispatcher->dispatch(
            'GET',
            '/.well-known/oauth-protected-resource/api'
        ));
        self::assertSame([Dispatcher::FOUND, $metadata, []], $dispatcher->dispatch(
            'GET',
            '/.well-known/oauth-protected-resource'
        ));
        self::assertSame(Dispatcher::FOUND, $dispatcher->dispatch('POST', '/oauth/token')[0]);
        self::assertSame(
            [Dispatcher::FOUND, [OAuthController::class, 'deviceAuthorization'], []],
            $dispatcher->dispatch('POST', '/oauth/device_authorization')
        );
        self::assertSame(Dispatcher::NOT_FOUND, $dispatcher->dispatch('POST', '/mcp')[0]);
        $config = $api->oauth($this->request);
        self::assertSame(self::API, $config->resourceMetadata($config->resourceAt('api'))['resource']);
        self::assertNull($config->resourceAt('mcp'));

        $mcp = simpleDispatcher(static function (RouteCollector $routes): void {
            Routes::register($routes, TestApplication::class);
        });
        self::assertSame([Dispatcher::FOUND, $metadata, ['resource' => 'mcp']], $mcp->dispatch(
            'GET',
            '/.well-known/oauth-protected-resource/mcp'
        ));
        self::assertSame(Dispatcher::FOUND, $mcp->dispatch('POST', '/mcp')[0]);
    }

    /** A GET of a project route (FakeAppRoute), with a bearer token when given. */
    private static function serve(string $uri, ?string $token = null): Response
    {
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'REMOTE_ADDR' => '10.0.0.1', 'HTTP_HOST' => 'app.test'];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        return Route::fromGlobals($server, [], [], [], [])->serve();
    }
}
