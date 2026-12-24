<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use Noirapi\Config;
use Noirapi\Lib\Http\PublicAddress;
use Noirapi\Lib\Http\TrustedProxies;
use Noirapi\Lib\Mcp\Http\OAuthController;
use Noirapi\Lib\Mcp\Mcp;
use Noirapi\Lib\Mcp\OAuth\Authorization;
use Noirapi\Lib\Mcp\OAuth\AuthorizationRequest;
use Noirapi\Lib\Mcp\OAuth\Client;
use Noirapi\Lib\Mcp\OAuth\ClientDocuments;
use Noirapi\Lib\Mcp\OAuth\OAuthError;
use Noirapi\Lib\Mcp\OAuth\Registration;
use Noirapi\Lib\Mcp\Server;
use Noirapi\Lib\RateLimit\RateLimit;
use Noirapi\Lib\Request;
use Noirapi\Lib\Response;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * What the authorization server refuses: requests made to cost much, apps that hide where the code goes, and
 * approvals the user did not give.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") it covers one kind of behaviour in many classes
 */
final class OAuthHardeningTest extends TestCase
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
        Config::set('rate_limits', null);
        Config::set('rate_limiter', null);
        RateLimit::reset();
    }

    private static function browser(string $method, array $server = []): Request
    {
        return Request::fromGlobals($server + ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/connect',
            'HTTP_HOST' => 'app.test', 'REMOTE_ADDR' => '192.0.2.9'], [], [], [], [], new TrustedProxies());
    }

    public function testALongFormCostsNoMoreThanItsLength(): void
    {
        $start = hrtime(true);
        $fields = Authorization::query(str_repeat('a&', 80_000) . 'b=1');
        $resources = Authorization::resources(implode(' ', array_map(static fn (int $number): string => "https://r/$number", range(1, 20_000))));

        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
        self::assertCount(80_000, $fields['a']);
        self::assertSame('1', $fields['b']);
        self::assertCount(20_000, $resources);
        self::assertSame(['123', 'https://r'], Authorization::resources('123 https://r/ https://r'));
    }

    public function testALongRequestIsRefused(): void
    {
        $request = self::browser('POST');
        $request->rawBody = str_repeat('a', 20_000);

        // not token() itself: its answer switches Tracy on, which stays on for the tests after this one
        $form = new ReflectionMethod(OAuthController::class, 'form');
        try {
            $form->invoke(new OAuthController($request, new Response(), []));
            self::fail('accepted');
        } catch (OAuthError $error) {
            self::assertSame(413, $error->status);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function redirects(): iterable
    {
        yield 'https' => ['https://client.example/cb?x=1', true];
        yield 'port' => ['https://client.example:8443/cb', true];
        yield 'loopback' => ['http://127.0.0.1:5000/cb', true];
        yield 'IPv6' => ['https://[2001:db8::1]/cb', true];
        yield 'a browser goes to evil.example' => ['https://evil.example\\@client.example/cb', false];
        yield 'user' => ['https://client.example@evil.example/cb', false];
        yield 'backslash in the path' => ['https://client.example/\\evil.example', false];
        yield 'line end' => ["https://client.example/cb\n", false];
        yield 'plain http' => ['http://client.example/cb', false];
        yield 'fragment' => ['https://client.example/cb#x', false];
    }

    #[DataProvider('redirects')]
    public function testRedirectUris(string $uri, bool $valid): void
    {
        self::assertSame($valid, Registration::isRedirectUri($uri));
        self::assertSame($valid, new Client(1, 'x', 'X', [$uri], 'none')->allowsRedirect($uri), 'one registered before too');
    }

    public function testTheConsentPageShowsWhereItLeads(): void
    {
        $client = new Client(1, 'x', 'X', ['https://trusted.example/cb', 'https://evil.example/cb'], 'none');
        $request = new AuthorizationRequest($client, 'https://evil.example/cb', '', '', '', '');

        self::assertSame('evil.example', $request->redirectHost());
        self::assertSame('trusted.example, evil.example', $client->redirectHost());
    }

    public function testNamesCannotTurnTheTextAround(): void
    {
        self::assertSame('Good app', Registration::name("Good\u{202E} app\n"));
        self::assertNull(Registration::name("\u{200B}"));
        self::assertNull(Registration::name(['x']));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, bool}>
     */
    public static function approvals(): iterable
    {
        yield 'own page' => ['POST', ['HTTP_ORIGIN' => 'https://app.test'], true];
        yield 'the issuer, behind a proxy' => ['POST', ['HTTP_ORIGIN' => 'https://app.test', 'HTTP_HOST' => 'internal'], true];
        yield 'another site' => ['POST', ['HTTP_ORIGIN' => 'https://evil.example'], false];
        yield 'a subdomain' => ['POST', ['HTTP_ORIGIN' => 'https://blog.app.test'], false];
        yield 'a hidden origin' => ['POST', ['HTTP_ORIGIN' => 'null'], false];
        yield 'a link' => ['GET', [], false];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('approvals')]
    public function testOnlyThePageOfTheSiteApproves(string $method, array $server, bool $accepted): void
    {
        [$client, $redirect] = $this->registered();
        $authorization = Mcp::authorization(self::browser($method, $server));
        $request = $authorization->request($authorization->client($client, $redirect), $this->authorize($client, $redirect));

        try {
            $authorization->approve($request, '1');
            self::assertTrue($accepted);
        } catch (OAuthError $error) {
            self::assertFalse($accepted);
            self::assertSame(403, $error->status);
        }
    }

    public function testDocumentHostsArePlainNames(): void
    {
        self::assertTrue(ClientDocuments::isDocumentUrl('https://client.example/app.json'));
        foreach (['x%2ey.example', 'exämple.com', '127.0.0.1', '0x7f.1', '[::1]', 'localhost'] as $host) {
            self::assertFalse(ClientDocuments::isDocumentUrl("https://$host/app.json"), $host);
        }
    }

    public function testIpv4InIpv6IsNotPublic(): void
    {
        foreach (['::127.0.0.1', '::ffff:0:127.0.0.1', '::ffff:127.0.0.1', '::1', '::'] as $address) {
            self::assertFalse(PublicAddress::isPublic($address), $address);
        }
        self::assertTrue(PublicAddress::isPublic('2606:4700::1'));
    }

    public function testRegistrationIsLimitedByDefault(): void
    {
        Config::set('rate_limiter', ['storage' => 'memory']);
        $limited = static fn (): bool => Server::limited(new Response(), 'oauth_register', '192.0.2.9') !== null;
        for ($i = 0; $i < RateLimit::DEFAULTS['oauth_register']['limit']; $i++) {
            self::assertFalse($limited());
        }
        self::assertTrue($limited());

        Config::set('rate_limits', ['oauth_register' => false]);
        self::assertFalse($limited());
    }
}
