<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use FastRoute\RouteCollector;
use Noirapi\Exceptions\TooManyRequestsException;
use Noirapi\Lib\Mcp\OAuth\DeviceApproval;
use Noirapi\Lib\Mcp\OAuth\DeviceRequest;
use Noirapi\Lib\Mcp\OAuth\OAuthError;
use Noirapi\Lib\Mcp\OAuth\OAuthServer;
use Noirapi\Lib\Response;
use Noirapi\Lib\Route;
use Noirapi\Lib\Security\Csrf;
use Noirapi\Config;
use Noirapi\Tests\Support\FakeAppRoute;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The device flow (RFC 8628) on the project's approval page: the user code lookup and its rate limit, approval (a
 * narrower scope, connection data), denial, and the CSRF check, also behind Route.
 */
#[CoversClass(DeviceApproval::class)]
#[CoversClass(DeviceRequest::class)]
final class DeviceApprovalTest extends TestCase
{
    use UsesDeviceFlow;

    #[Override]
    protected function setUp(): void
    {
        $this->useDeviceFlow();
    }

    #[Override]
    protected function tearDown(): void
    {
        self::resetDeviceFlow();
        FakeAppRoute::$routes = null;
    }

    public function testAnApprovalMayNarrowTheScope(): void
    {
        $codes = $this->codes('kiosk', ['scope' => 'tools extra', 'resource' => self::API]);
        $devices = OAuthServer::devices($this->request);
        $pending = $devices->pending($this->request, $codes['user_code']);
        self::assertNotNull($pending);
        self::assertSame('tools extra', $pending->scope);
        self::assertSame('invalid_scope', self::error(fn () => $devices->approve($this->form(), $pending, '1', 'other')));
        $devices->approve($this->form(), $pending, '1', 'extra');
        self::assertSame('extra', $this->poll((string) $codes['device_code'], 'kiosk')['scope']);

        self::assertSame('invalid_target', self::error(fn () => $this->codes('kiosk', ['resource' => 'https://app.test/mcp'])));
    }

    public function testDeny(): void
    {
        $codes = $this->codes();
        $devices = OAuthServer::devices($this->request);
        $pending = $devices->pending($this->request, $codes['user_code']);
        self::assertNotNull($pending);
        $devices->deny($this->form(), $pending);

        self::assertSame('access_denied', self::error(fn () => $this->poll((string) $codes['device_code'])));
        self::assertNull($devices->pending($this->request, $codes['user_code']));
        self::assertSame('expired_token', self::error(fn () => $devices->approve($this->form(), $pending, '1')), 'answered');
    }

    public function testApprovalNeedsAPostWithTheCsrfToken(): void
    {
        $codes = $this->codes();
        $devices = OAuthServer::devices($this->request);
        $pending = $devices->pending($this->request, $codes['user_code']);
        self::assertNotNull($pending);
        $token = Csrf::token();
        $refused = [
            'a GET (a link)'      => $this->form('GET', [Csrf::FIELD => $token]),
            'no token'            => $this->form('POST', []),
            'a wrong token'       => $this->form('POST', [Csrf::FIELD => str_repeat('0', 64)]),
            'another site'        => $this->form('POST', [Csrf::FIELD => $token], ['HTTP_ORIGIN' => 'https://evil.example']),
        ];
        foreach ($refused as $what => $request) {
            try {
                $devices->approve($request, $pending, '1');
                self::fail('approved with ' . $what);
            } catch (OAuthError $e) {
                self::assertSame(403, $e->status, $what);
            }
            self::assertSame(403, self::failure(static fn () => $devices->deny($request, $pending))[1], 'denied with ' . $what);
        }
        self::assertSame('authorization_pending', self::error(fn () => $this->poll((string) $codes['device_code'])));
        $devices->approve($this->form('POST', [Csrf::FIELD => $token], ['HTTP_ORIGIN' => 'https://app.test']), $pending, '1');
        self::addToAssertionCount(1);
    }

    public function testTheApprovalPageThroughRoute(): void
    {
        FakeAppRoute::$routes = static function (RouteCollector $routes): void {
            $routes->post('/device/approve', [DeviceController::class, 'approve']);
            $routes->post('/device/deny', [DeviceController::class, 'deny']);
        };
        $codes = $this->codes();
        Config::set('csrf', true);
        $token = Csrf::token();
        self::assertSame(302, self::serve('/device/approve', ['user_code' => $codes['user_code']])->getStatus(), 'Route: no token');
        $approved = self::serve('/device/approve', ['user_code' => $codes['user_code'], Csrf::FIELD => $token]);
        self::assertSame([200, 'approved'], [$approved->getStatus(), $approved->getBody()], 'Route checked the token');
        self::assertArrayHasKey('access_token', $this->poll((string) $codes['device_code']));

        Config::set('csrf', null);
        $codes = $this->codes();
        $refused = self::serve('/device/deny', ['user_code' => $codes['user_code']]);
        self::assertSame([403, 'invalid_request'], [$refused->getStatus(), $refused->getBody()], 'csrf off: checked anyway');
        self::assertSame('denied', self::serve('/device/deny', ['user_code' => $codes['user_code'], Csrf::FIELD => $token])->getBody());
        self::assertSame('access_denied', self::error(fn () => $this->poll((string) $codes['device_code'])));
    }

    public function testUserCodeLookupsAreRateLimited(): void
    {
        $devices = OAuthServer::devices($this->request);
        for ($attempt = 0; $attempt < 10; $attempt++) {
            self::assertNull($devices->pending($this->request, 'BCDF-GHJK'));
        }
        $this->expectException(TooManyRequestsException::class);
        $devices->pending($this->request, 'BCDF-GHJK');
    }

    /**
     * A form POST through Route.
     *
     * @param array<string, string> $post
     */
    private static function serve(string $uri, array $post): Response
    {
        return Route::fromGlobals(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $uri, 'REMOTE_ADDR' => self::DEVICE_IP,
            'HTTP_HOST' => 'app.test'], [], $post, [], [])->serve();
    }
}
