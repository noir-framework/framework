<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use InvalidArgumentException;
use LogicException;
use Noirapi\Config;
use Noirapi\Lib\Mcp\Mcp;
use Noirapi\Lib\Mcp\OAuth\Authorization;
use Noirapi\Lib\Mcp\OAuth\AuthorizationRequest;
use Noirapi\Lib\Mcp\OAuth\Grant;
use Noirapi\Lib\Mcp\OAuth\OAuthConfig;
use Noirapi\Lib\Mcp\OAuth\OAuthError;
use Noirapi\Lib\Mcp\OAuth\OAuthServer;
use Noirapi\Lib\Mcp\OAuth\Tokens;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Tokens for more than the MCP endpoint: named resources (RFC 8707 audiences, several per token) and their metadata
 * (RFC 9728). ApiAccessTest has the API guard and the server without MCP.
 */
#[CoversClass(OAuthConfig::class)]
#[CoversClass(Authorization::class)]
#[CoversClass(AuthorizationRequest::class)]
#[CoversClass(Tokens::class)]
#[CoversClass(Grant::class)]
#[CoversClass(OAuthServer::class)]
final class ResourcesTest extends TestCase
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
        Config::set('oauth', null);
    }

    public function testWhereTheApplicationComesFrom(): void
    {
        self::assertSame($this->app, OAuthServer::application(), 'the MCP server\'s');
        $registry = new ReflectionProperty(Mcp::class, 'application');
        $registry->setValue(null, null);

        OAuthServer::use(null);
        Config::set('oauth', ['application' => TestApplication::class]);
        self::assertInstanceOf(TestApplication::class, OAuthServer::application());

        OAuthServer::use(null);
        Config::set('oauth', null);
        $this->expectException(LogicException::class);
        OAuthServer::application();
    }

    public function testNamedResourcesAndTheirMetadata(): void
    {
        $config = $this->app->oauth($this->request);
        self::assertSame(['mcp' => self::MCP, 'api' => self::API], $config->resources());
        self::assertSame(self::MCP, $config->defaultResource());
        self::assertSame('api', $config->resourceAt('api'));
        self::assertSame('mcp', $config->resourceAt(''));
        self::assertNull($config->resourceAt('other'));
        self::assertSame('https://app.test/.well-known/oauth-protected-resource/api', $config->resourceMetadataUrl('api'));
        self::assertSame('https://app.test/.well-known/oauth-protected-resource/mcp', $config->resourceMetadataUrl());
        self::assertSame(self::API, $config->resourceMetadata('api')['resource']);
        self::assertSame(self::MCP, $config->resourceMetadata()['resource']);

        $noMcp = new TestApplication(['api' => '/api'], '')->oauth($this->request);
        self::assertSame(['api' => self::API], $noMcp->resources());
        self::assertSame(self::API, $noMcp->defaultResource());
        self::assertSame(self::API, $noMcp->resourceMetadata()['resource']);
        self::assertSame('api', $noMcp->resourceAt(''));

        foreach ([['mcp' => '/x'], ['api' => 'https://other.test/api'], ['api' => '/'], ['api' => '/a?b']] as $bad) {
            try {
                new OAuthConfig('https://app.test', ['tools'], 'Test', '/connect', resources: $bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $config->resourceMetadata('other');
    }

    public function testRepeatedFieldsOfAQueryString(): void
    {
        self::assertSame(
            ['resource' => [self::MCP, self::API], 'state' => 'a b', 'empty' => ''],
            Authorization::query('resource=' . urlencode(self::MCP) . '&resource=' . urlencode(self::API)
                . '&state=a+b&&empty'),
        );
        self::assertSame([self::MCP, self::API], Authorization::resources([self::MCP . '/', self::API, self::MCP, 7]));
        self::assertSame([self::MCP, self::API], Authorization::resources(self::MCP . ' ' . self::API));
        self::assertSame([], Authorization::resources(null));
    }

    public function testATokenForSeveralResources(): void
    {
        [$client, $pair, $request] = $this->signIn([self::MCP, self::API]);
        self::assertSame([self::MCP, self::API], $request->resources());
        self::assertSame(self::MCP . ' ' . self::API, $request->fields()['resource'], 'the consent form round-trips');

        $tokens = Mcp::tokens($this->request);
        $grant = $tokens->authenticate('Bearer ' . $pair['access_token']);
        self::assertNotNull($grant, 'the MCP endpoint by default');
        self::assertSame([self::MCP, self::API], $grant->resources());
        self::assertSame($client, $grant->client);
        self::assertNotNull($tokens->authenticate('Bearer ' . $pair['access_token'], self::API));
        self::assertNull($tokens->authenticate('Bearer ' . $pair['access_token'], 'https://app.test/other'));

        [, $apiOnly] = $this->signIn([self::API]);
        self::assertNull($tokens->authenticate('Bearer ' . $apiOnly['access_token']), 'not for MCP');
        self::assertNotNull($tokens->authenticate('Bearer ' . $apiOnly['access_token'], self::API));

        [, $default] = $this->signIn([]);
        self::assertSame(self::MCP, $tokens->authenticate('Bearer ' . $default['access_token'])?->resource);
    }

    public function testResourcesNotOnOfferAreRefused(): void
    {
        $authorization = Mcp::authorization($this->request);
        [$client, $redirect] = $this->registered();
        try {
            $authorization->request($authorization->client($client, $redirect), ['resource' => [self::API,
                'https://app.test/other']] + $this->authorize($client, $redirect));
            self::fail('a resource the server does not have');
        } catch (OAuthError $e) {
            self::assertSame('invalid_target', $e->error);
        }

        $request = $authorization->request($authorization->client($client, $redirect), ['resource' => self::API]
            + $this->authorize($client, $redirect));
        parse_str((string) parse_url($authorization->approve($request, '1'), PHP_URL_QUERY), $query);
        try {
            Mcp::tokens($this->request)->token(['grant_type' => 'authorization_code', 'code' => $query['code'],
                'client_id' => $client, 'code_verifier' => self::VERIFIER, 'resource' => [self::API, self::MCP]], null);
            self::fail('a token for more than the code');
        } catch (OAuthError $e) {
            self::assertSame('invalid_target', $e->error);
        }
    }

    public function testTokensTakeSeveralResources(): void
    {
        [$client, $redirect] = $this->registered();
        $authorization = Mcp::authorization($this->request);
        $request = $authorization->request($authorization->client($client, $redirect), ['resource' => [self::MCP,
            self::API]] + $this->authorize($client, $redirect));
        parse_str((string) parse_url($authorization->approve($request, '1'), PHP_URL_QUERY), $query);
        $body = http_build_query(['grant_type' => 'authorization_code', 'code' => (string) $query['code'],
            'client_id' => $client, 'code_verifier' => self::VERIFIER]) . '&resource=' . urlencode(self::API)
            . '&resource=' . urlencode(self::MCP);
        $fields = Authorization::query($body);
        self::assertSame([self::API, self::MCP], $fields['resource']);

        $pair = Mcp::tokens($this->request)->token($fields, null);
        self::assertSame([self::MCP, self::API], Mcp::tokens($this->request)
            ->authenticate('Bearer ' . $pair['access_token'], self::API)?->resources());
    }
}
