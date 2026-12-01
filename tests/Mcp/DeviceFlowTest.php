<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use InvalidArgumentException;
use Noirapi\Lib\Mcp\Mcp;
use Noirapi\Lib\Mcp\OAuth\DeviceAuthorization;
use Noirapi\Lib\Mcp\OAuth\DeviceCode;
use Noirapi\Lib\Mcp\OAuth\FirstPartyClient;
use Noirapi\Lib\Mcp\OAuth\MemoryDeviceStore;
use Noirapi\Lib\Mcp\OAuth\OAuthConfig;
use Noirapi\Lib\Mcp\OAuth\OAuthError;
use Noirapi\Lib\Mcp\OAuth\OAuthServer;
use Noirapi\Lib\Mcp\OAuth\Tokens;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The OAuth 2.0 Device Authorization Grant (RFC 8628), the app's side: off by default, the device authorization
 * endpoint and the apps allowed to use it, and polling the token endpoint (authorization_pending, slow_down,
 * expired_token, access_denied, one use).
 */
#[CoversClass(DeviceAuthorization::class)]
#[CoversClass(DeviceCode::class)]
#[CoversClass(MemoryDeviceStore::class)]
#[CoversClass(Tokens::class)]
#[CoversClass(OAuthConfig::class)]
#[CoversClass(FirstPartyClient::class)]
final class DeviceFlowTest extends TestCase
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
    }

    public function testOffByDefault(): void
    {
        $off = new TestApplication(['api' => '/api'], '/mcp', [
            new FirstPartyClient('tvapp', 'Ledger for TV', ['http://127.0.0.1/callback']),
        ]);
        Mcp::use($off);
        $metadata = $off->oauth($this->request)->serverMetadata();
        self::assertArrayNotHasKey('device_authorization_endpoint', $metadata);
        self::assertSame(['authorization_code', 'refresh_token'], $metadata['grant_types_supported']);

        self::assertSame('unsupported_grant_type', self::error(fn () => new DeviceAuthorization($off->oauth($this->request), $off->store())
            ->issue(['client_id' => 'tvapp'], null, self::DEVICE_IP)));
        $tokens = Mcp::tokens($this->request);
        Mcp::authorization($this->request)->client('tvapp', 'http://127.0.0.1:5000/callback');
        self::assertSame('unsupported_grant_type', self::error(static fn () => $tokens->token(['client_id' => 'tvapp',
            'grant_type' => DeviceAuthorization::GRANT_TYPE, 'device_code' => str_repeat('a', 64)], null)));

        try {
            new OAuthConfig('https://app.test', ['tools'], 'Test', '/connect', clients: [
                new FirstPartyClient('tvapp', 'Ledger for TV', [], device: true),
            ]);
            self::fail('a device client without devicePath');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
        foreach ([['/device', 601], ['/device', 0], ['device', 600], ['/de vice', 600]] as [$path, $ttl]) {
            try {
                new OAuthConfig('https://app.test', ['tools'], 'Test', '/connect', devicePath: $path, deviceTtl: $ttl);
                self::fail('accepted ' . $path . ' ' . $ttl);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        try {
            new FirstPartyClient('tvapp', 'Ledger for TV', []);
            self::fail('no redirect URI without the device flow');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    public function testMetadataWhenOn(): void
    {
        $metadata = $this->app->oauth($this->request)->serverMetadata();
        self::assertSame('https://app.test/oauth/device_authorization', $metadata['device_authorization_endpoint']);
        self::assertSame(['authorization_code', 'refresh_token', DeviceAuthorization::GRANT_TYPE], $metadata['grant_types_supported']);
    }

    public function testTheWholeFlow(): void
    {
        $before = time();
        $codes = $this->codes('tvapp', ['scope' => 'tools extra']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $codes['device_code']);
        self::assertMatchesRegularExpression('/^[BCDFGHJKLMNPQRSTVWXZ]{4}-[BCDFGHJKLMNPQRSTVWXZ]{4}$/', (string) $codes['user_code']);
        self::assertSame('https://app.test/device', $codes['verification_uri']);
        self::assertSame('https://app.test/device?user_code=' . $codes['user_code'], $codes['verification_uri_complete']);
        self::assertSame([600, 5], [$codes['expires_in'], $codes['interval']]);
        self::assertSame('authorization_pending', self::error(fn () => $this->poll((string) $codes['device_code'])));

        $devices = OAuthServer::devices($this->request);
        $typed = strtolower(str_replace('-', '', (string) $codes['user_code']));
        $pending = $devices->pending($this->request, $typed);
        self::assertNotNull($pending, 'any case, without the dash');
        self::assertSame([$codes['user_code'], 'Ledger for TV', self::DEVICE_IP, true], [$pending->userCode,
            $pending->client->name, $pending->deviceIp, $pending->firstParty]);
        self::assertGreaterThanOrEqual($before, $pending->requestedAt);
        self::assertSame($pending->requestedAt + 600, $pending->expiresAt);
        self::assertSame(['tools', [self::API]], [$pending->scope, $pending->resources()], 'its own scopes and API');
        self::assertSame(['user_code' => $codes['user_code']], $pending->fields());

        $devices->approve($this->form(), $pending, '1', null, ['companies' => [3]]);
        self::assertNull($devices->pending($this->request, $codes['user_code']), 'answered');

        $pair = $this->poll((string) $codes['device_code']);
        self::assertSame(['Bearer', 600, 'tools'], [$pair['token_type'], $pair['expires_in'], $pair['scope']]);
        $grant = Mcp::tokens($this->request)->authenticate('Bearer ' . $pair['access_token'], self::API);
        self::assertSame(['1', 'tvapp', ['companies' => [3]]], [$grant?->subject, $grant?->client, $grant?->data]);
        self::assertSame('invalid_grant', self::error(fn () => $this->poll((string) $codes['device_code'])), 'one use');

        $refreshed = Mcp::tokens($this->request)->token(['grant_type' => 'refresh_token', 'client_id' => 'tvapp',
            'refresh_token' => $pair['refresh_token']], null);
        self::assertSame(600, $refreshed['expires_in']);
    }

    public function testSlowDown(): void
    {
        $codes = $this->codes();
        $deviceCode = (string) $codes['device_code'];
        self::assertSame('authorization_pending', self::error(fn () => $this->poll($deviceCode)));
        self::assertSame('slow_down', self::error(fn () => $this->poll($deviceCode)));
        self::assertSame('slow_down', self::error(fn () => $this->poll($deviceCode)));
        self::assertSame(15, $this->app->memory->devices()->pollDevice(hash('sha256', $deviceCode), time())[0]->interval ?? null);

        $devices = OAuthServer::devices($this->request);
        $pending = $devices->pending($this->request, $codes['user_code']);
        self::assertNotNull($pending);
        $devices->approve($this->form(), $pending, '1');
        self::assertArrayHasKey('access_token', $this->poll($deviceCode), 'approved: no slow_down');
    }

    public function testExpiry(): void
    {
        $this->codes();
        $client = $this->app->memory->client('tvapp');
        self::assertNotNull($client);
        $old = time() - 700;
        $this->app->memory->devices()->addDevice(
            hash('sha256', str_repeat('e', 64)),
            hash('sha256', 'BCDFGHJK'),
            new DeviceCode($client, 'tools', self::API, self::DEVICE_IP, $old, $old + 600),
        );

        self::assertNull(OAuthServer::devices($this->request)->pending($this->request, 'BCDF-GHJK'));
        self::assertSame('expired_token', self::error(fn () => $this->poll(str_repeat('e', 64))));
    }

    public function testAnAccountNoLongerAllowedGetsNoTokens(): void
    {
        $codes = $this->codes();
        $devices = OAuthServer::devices($this->request);
        $pending = $devices->pending($this->request, $codes['user_code']);
        self::assertNotNull($pending);
        $devices->approve($this->form(), $pending, '2');
        self::assertSame('invalid_grant', self::error(fn () => $this->poll((string) $codes['device_code'])));
    }

    public function testOnlyTheAppsAllowedAndTheirOwnCodes(): void
    {
        $endpoint = new DeviceAuthorization($this->app->oauth($this->request), $this->app->store());
        $devices = OAuthServer::devices($this->request);
        self::assertSame('unauthorized_client', self::error(fn () => $endpoint->issue(['client_id' => 'desktop'], null, self::DEVICE_IP)));
        $registered = Mcp::registration($this->request)->register(['redirect_uris' => ['https://client.example/cb'],
            'token_endpoint_auth_method' => 'none']);
        self::assertSame('unauthorized_client', self::error(fn () => $endpoint->issue(['client_id' => $registered['client_id']], null, self::DEVICE_IP)));
        try {
            $endpoint->issue(['client_id' => 'nobody'], null, self::DEVICE_IP);
            self::fail('an unknown app');
        } catch (OAuthError $e) {
            self::assertSame(['invalid_client', 401], [$e->error, $e->status]);
        }
        self::assertArrayHasKey('device_code', $endpoint->issue([], 'Basic ' . base64_encode('kiosk:'), self::DEVICE_IP), 'Basic');

        $codes = $this->codes('tvapp');
        $pending = $devices->pending($this->request, $codes['user_code']);
        self::assertNotNull($pending);
        $devices->approve($this->form(), $pending, '1');
        self::assertSame('invalid_grant', self::error(fn () => $this->poll((string) $codes['device_code'], 'kiosk')), 'another app');
        $tokens = Mcp::tokens($this->request);
        self::assertSame('unauthorized_client', self::error(static fn () => $tokens->token(['client_id' => $registered['client_id'],
            'grant_type' => DeviceAuthorization::GRANT_TYPE, 'device_code' => $codes['device_code']], null)));
        self::assertSame('invalid_grant', self::error(fn () => $this->poll('not-a-code')));
        self::assertArrayHasKey('access_token', $this->poll((string) $codes['device_code']), 'still there for its app');
    }

    public function testUserCodes(): void
    {
        self::assertSame('BCDFGHJK', DeviceAuthorization::normalize('bcdf-ghjk'));
        self::assertSame('BCDFGHJK', DeviceAuthorization::normalize(' BCDF GHJK '));
        foreach (['BCDF-GHJA', 'BCDF-GHJ', 'BCDF-GHJKL', 'BCDF_GHJK', ''] as $bad) {
            self::assertNull(DeviceAuthorization::normalize($bad), $bad);
        }
        self::assertNull(OAuthServer::devices($this->request)->pending($this->request, ['BCDF-GHJK']));
    }
}
