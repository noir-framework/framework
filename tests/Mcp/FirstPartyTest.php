<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use InvalidArgumentException;
use Noirapi\Config;
use Noirapi\Lib\Mcp\Mcp;
use Noirapi\Lib\Mcp\OAuth\Authorization;
use Noirapi\Lib\Mcp\OAuth\AuthorizationRequest;
use Noirapi\Lib\Mcp\OAuth\FirstPartyClient;
use Noirapi\Lib\Mcp\OAuth\OAuthConfig;
use Noirapi\Lib\Mcp\OAuth\OAuthError;
use Noirapi\Lib\Mcp\OAuth\OAuthServer;
use Noirapi\Lib\Mcp\OAuth\Tokens;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The project's own desktop app, named in the config: loopback redirects on any port, its own resources, scopes and
 * token lifetimes, and AuthorizationRequest::$firstParty for the consent page.
 */
#[CoversClass(FirstPartyClient::class)]
#[CoversClass(OAuthConfig::class)]
#[CoversClass(Authorization::class)]
#[CoversClass(AuthorizationRequest::class)]
#[CoversClass(Tokens::class)]
final class FirstPartyTest extends TestCase
{
    use SignsIn;

    private const string CALLBACK = 'http://127.0.0.1/callback';

    #[Override]
    protected function setUp(): void
    {
        $this->useApplication();
        $this->app = self::application();
        Mcp::use($this->app);
    }

    #[Override]
    protected function tearDown(): void
    {
        OAuthServer::use(null);
        Config::set('oauth', null);
    }

    private static function application(string $name = 'Fakturirane for Windows'): TestApplication
    {
        return new TestApplication(['api' => '/api'], '/mcp', [
            new FirstPartyClient('desktop', $name, [self::CALLBACK, 'http://[::1]/callback'], ['api'], ['tools'], 600, 7200),
        ]);
    }

    public function testWhatTheConfigAccepts(): void
    {
        $bad = [
            ['ab', 'App', [self::CALLBACK]], ['Desktop', 'App', [self::CALLBACK]],
            [str_repeat('a1', 16), 'App', [self::CALLBACK]], ['https://app.test/m.json', 'App', [self::CALLBACK]],
            ['desktop', ' ', [self::CALLBACK]], ['desktop', 'App', []],
            ['desktop', 'App', ['http://localhost/callback']], ['desktop', 'App', ['http://127.0.0.1:8080/callback']],
            ['desktop', 'App', ['https://127.0.0.1/callback']], ['desktop', 'App', ['http://10.0.0.1/callback']],
            ['desktop', 'App', [self::CALLBACK . '?x=1']],
        ];
        foreach ($bad as [$id, $name, $uris]) {
            self::assertRefused(static fn () => new FirstPartyClient($id, $name, $uris), $id . ' ' . implode(' ', $uris));
        }
        self::assertRefused(static fn () => new FirstPartyClient('desktop', 'App', [self::CALLBACK], accessTtl: 0), 'ttl');

        $config = static fn (FirstPartyClient ...$clients) => new OAuthConfig(
            'https://app.test',
            ['tools', 'extra'],
            'Test',
            '/connect',
            resources: ['api' => '/api'],
            clients: $clients
        );
        self::assertRefused(static fn () => $config(new FirstPartyClient('desktop', 'App', [self::CALLBACK], ['other'])), 'resource');
        self::assertRefused(static fn () => $config(new FirstPartyClient('desktop', 'App', [self::CALLBACK], [], ['nope'])), 'scope');
        $twice = new FirstPartyClient('desktop', 'App', [self::CALLBACK]);
        self::assertRefused(static fn () => $config($twice, $twice), 'the same id twice');

        $client = $config(new FirstPartyClient('desktop', 'App', [self::CALLBACK], ['api', 'mcp']))->clients['desktop'];
        self::assertSame(['api' => self::API, 'mcp' => self::MCP], $client->resourcesOf(['mcp' => self::MCP, 'api' => self::API]));
        self::assertSame(['tools', 'extra'], $client->scopesOf(['tools', 'extra']));
    }

    public function testSignInFromTheDesktop(): void
    {
        $authorization = Mcp::authorization($this->request);
        $client = $authorization->client('desktop', 'http://127.0.0.1:53124/callback');
        self::assertSame(['desktop', 'Fakturirane for Windows'], [$client->clientId, $client->name]);
        self::assertSame($client->id, $this->app->memory->client('desktop')?->id, 'stored: grants refer to it');
        self::assertSame($client->id, $authorization->client('desktop', 'http://[::1]:6000/callback')->id);
        foreach (['http://localhost:53124/callback', 'http://127.0.0.1:53124/other', 'https://client.example/cb'] as $uri) {
            self::assertRefused(static fn () => $authorization->client('desktop', $uri), $uri, OAuthError::class);
        }

        $redirect = 'http://127.0.0.1:53124/callback';
        $request = $authorization->request($client, ['scope' => 'tools extra'] + $this->authorize('desktop', $redirect));
        self::assertTrue($request->firstParty);
        self::assertSame([self::API, 'tools'], [$request->resource, $request->scope], 'its own resources and scopes');
        $mcp = ['resource' => self::MCP] + $this->authorize('desktop', $redirect);
        self::assertRefused(
            static fn () => $authorization->request($client, $mcp),
            'not one of its resources',
            OAuthError::class
        );

        parse_str((string) parse_url($authorization->approve($request, '1'), PHP_URL_QUERY), $back);
        $tokens = Mcp::tokens($this->request);
        $pair = $tokens->token(['grant_type' => 'authorization_code', 'code' => $back['code'], 'client_id' => 'desktop',
            'code_verifier' => self::VERIFIER], null);
        self::assertSame(600, $pair['expires_in'], 'its own access lifetime');
        self::assertSame('desktop', $tokens->authenticate('Bearer ' . $pair['access_token'], self::API)?->client);

        $refreshed = $tokens->token(['grant_type' => 'refresh_token', 'refresh_token' => $pair['refresh_token'],
            'client_id' => 'desktop'], null);
        self::assertSame(600, $refreshed['expires_in']);

        $renamed = self::application('Fakturirane');
        $renamed->memory = $this->app->memory;
        Mcp::use($renamed);
        self::assertSame('Fakturirane', Mcp::authorization($this->request)->client('desktop', $redirect)->name, 'synced');

        $gone = new TestApplication(['api' => '/api']);
        $gone->memory = $this->app->memory;
        $config = $gone->oauth($this->request);
        self::assertRefused(static fn () => new Tokens($config, $gone->memory)->token([
            'grant_type' => 'refresh_token', 'refresh_token' => $refreshed['refresh_token'], 'client_id' => 'desktop',
        ], null), 'no longer in the config', OAuthError::class);
    }

    public function testRegisteredAppsAreNotFirstParty(): void
    {
        [, $pair, $request] = $this->signIn([self::API]);
        self::assertFalse($request->firstParty);
        self::assertSame(3600, $pair['expires_in']);
    }

    /**
     * @param callable(): mixed $call
     * @param class-string<\Throwable> $class
     */
    private static function assertRefused(callable $call, string $what, string $class = InvalidArgumentException::class): void
    {
        try {
            $call();
            self::fail('accepted: ' . $what);
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e, $what . ': ' . $e->getMessage());
        }
    }
}
