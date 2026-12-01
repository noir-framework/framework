<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use Noirapi\Config;
use Noirapi\Lib\Http\TrustedProxies;
use Noirapi\Lib\Mcp\Mcp;
use Noirapi\Lib\Mcp\OAuth\DeviceAuthorization;
use Noirapi\Lib\Mcp\OAuth\FirstPartyClient;
use Noirapi\Lib\Mcp\OAuth\OAuthError;
use Noirapi\Lib\Mcp\OAuth\OAuthServer;
use Noirapi\Lib\RateLimit\RateLimit;
use Noirapi\Lib\Request;
use Noirapi\Lib\Security\Csrf;

/**
 * The device flow tests' application (device-flow apps `tvapp` and `kiosk`, browser-only `desktop`, the page at
 * /device), with the device authorization endpoint, polls of the token endpoint and the approval page's form.
 */
trait UsesDeviceFlow
{
    private const string API = 'https://app.test/api';
    private const string DEVICE_IP = '192.0.2.10';

    private TestApplication $app;
    private Request $request;

    private function useDeviceFlow(): void
    {
        $this->app = new TestApplication(['api' => '/api'], '/mcp', [
            new FirstPartyClient('tvapp', 'Ledger for TV', [], ['api'], ['tools'], 600, 7200, device: true),
            new FirstPartyClient('kiosk', 'Ledger kiosk', [], ['api'], device: true),
            new FirstPartyClient('desktop', 'Ledger for Windows', ['http://127.0.0.1/callback']),
        ], '/device');
        OAuthServer::use(null);
        Mcp::use($this->app);
        $this->request = Request::fromGlobals(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'app.test',
            'REMOTE_ADDR' => self::DEVICE_IP], [], [], [], [], new TrustedProxies());
        self::resetDeviceFlow();
        Config::set('rate_limiter', ['storage' => 'memory']);
    }

    private static function resetDeviceFlow(): void
    {
        OAuthServer::use(null);
        Config::set('rate_limiter', null);
        Config::set('csrf', null);
        RateLimit::reset();
        $_SESSION = [];
    }

    /**
     * The device authorization endpoint's answer to app $clientId.
     *
     * @param array<string, string> $fields
     * @return array<string, string|int>
     */
    private function codes(string $clientId = 'tvapp', array $fields = []): array
    {
        $endpoint = new DeviceAuthorization($this->app->oauth($this->request), $this->app->store());

        return $endpoint->issue(['client_id' => $clientId] + $fields, null, self::DEVICE_IP);
    }

    /**
     * A poll of the token endpoint.
     *
     * @return array<string, mixed>
     */
    private function poll(string $deviceCode, string $clientId = 'tvapp'): array
    {
        return Mcp::tokens($this->request)->token(['grant_type' => DeviceAuthorization::GRANT_TYPE,
            'device_code' => $deviceCode, 'client_id' => $clientId], null);
    }

    /**
     * The approval page's form, as the browser sends it (a POST with the session's CSRF token by default).
     *
     * @param ?array<string, string> $post
     * @param array<string, string> $server
     */
    private function form(string $method = 'POST', ?array $post = null, array $server = []): Request
    {
        $server += ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/device', 'HTTP_HOST' => 'app.test',
            'REMOTE_ADDR' => '192.0.2.20'];

        return Request::fromGlobals($server, [], $post ?? [Csrf::FIELD => Csrf::token()], [], [], new TrustedProxies());
    }

    /**
     * The OAuth error $call throws: [error code, HTTP status].
     *
     * @param callable(): mixed $call
     * @return array{string, int}
     */
    private static function failure(callable $call): array
    {
        try {
            $call();
        } catch (OAuthError $e) {
            return [$e->error, $e->status];
        }
        self::fail('no error');
    }

    /**
     * The OAuth error code $call throws.
     *
     * @param callable(): mixed $call
     */
    private static function error(callable $call): string
    {
        return self::failure($call)[0];
    }
}
