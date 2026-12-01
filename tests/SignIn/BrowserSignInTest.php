<?php

declare(strict_types=1);

namespace Noirapi\Tests\SignIn;

use Noirapi\Config;
use Noirapi\Exceptions\ConfigException;
use Noirapi\Lib\Response;
use Noirapi\Lib\Session;
use Noirapi\Lib\SignIn\BrowserSignIn;
use Noirapi\Lib\SignIn\DeviceSignIn;
use Noirapi\Lib\SignIn\SignIn;
use Noirapi\Lib\SignIn\SignInConfig;
use Noirapi\Lib\SignIn\SignInError;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;

final class BrowserSignInTest extends TestCase
{
    private const string REDIRECT = 'http://127.0.0.1:50123/cb';

    #[After]
    public function forgetTheSession(): void
    {
        $_SESSION = [];
        Config::set('sign_in', null);
    }

    private static function config(string $flow = 'browser'): SignInConfig
    {
        return SignInConfig::fromArray([
            'flow' => $flow,
            'client_id' => 'myapp-desktop',
            'authorize_url' => 'https://id.example.com/oauth/authorize',
            'token_url' => 'https://id.example.com/oauth/token',
            'device_url' => 'https://id.example.com/oauth/device',
            'scope' => 'openid offline_access',
            'resource' => 'https://api.example.com',
        ]);
    }

    public function testTheConfigNamesWhatItsFlowNeeds(): void
    {
        self::assertSame('/sign-in/done', self::config()->returnPath);
        self::assertInstanceOf(BrowserSignIn::class, new BrowserSignIn(self::config()));
        $cases = [
            ['flow' => 'popup', 'client_id' => 'a', 'token_url' => 'https://x', 'authorize_url' => 'https://x'],
            ['client_id' => '', 'token_url' => 'https://x', 'authorize_url' => 'https://x'],
            ['client_id' => 'a', 'token_url' => 'http://x', 'authorize_url' => 'https://x'],
            ['client_id' => 'a', 'token_url' => 'https://x'],
            ['flow' => 'device', 'client_id' => 'a', 'token_url' => 'https://x'],
            ['client_id' => 'a', 'token_url' => 'https://x', 'authorize_url' => 'https://x', 'return_path' => '//evil.example.com'],
        ];
        foreach ($cases as $bad) {
            try {
                SignInConfig::fromArray($bad);
                self::fail('accepted: ' . json_encode($bad));
            } catch (ConfigException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUrlHasStateAndPkceNoRedirect(): void
    {
        $begun = new BrowserSignIn(self::config())->begin();
        parse_str((string) parse_url($begun['url'], PHP_URL_QUERY), $query);

        self::assertStringStartsWith('https://id.example.com/oauth/authorize?', $begun['url']);
        self::assertSame('code', $query['response_type']);
        self::assertSame('myapp-desktop', $query['client_id']);
        self::assertSame($begun['state'], $query['state']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame(rtrim(strtr(base64_encode(hash('sha256', $begun['verifier'], true)), '+/', '-_'), '='), $query['code_challenge']);
        self::assertArrayNotHasKey('redirect_uri', $query, 'the shell adds its own loopback redirect');
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $begun['verifier']);
    }

    public function testStartSetsTheShellsHeaders(): void
    {
        $response = new BrowserSignIn(self::config())->start(new Response());
        $headers = $response->getHeaders();

        self::assertStringStartsWith('https://id.example.com/oauth/authorize?', (string) $headers[BrowserSignIn::HEADER]);
        self::assertSame('/sign-in/done', $headers[BrowserSignIn::RETURN_HEADER]);
        self::assertIsString(Session::get('noirapi_sign_in', 'browser')['verifier'] ?? null);
    }

    public function testCodeIsExchangedWithVerifier(): void
    {
        $server = new FakeTransport()->answer(200, ['access_token' => 'a1', 'refresh_token' => 'r1', 'expires_in' => 600, 'scope' => 'openid']);
        $signIn = new BrowserSignIn(self::config(), $server);
        Session::set('noirapi_sign_in', 'browser', ['state' => 's1', 'verifier' => 'v1']);

        $tokens = $signIn->finish(['code' => 'c1', 'state' => 's1', 'redirect_uri' => self::REDIRECT], 1000);

        self::assertSame(['a1', 'r1', 1600], [$tokens->accessToken, $tokens->refreshToken, $tokens->expiresAt]);
        self::assertSame([['https://id.example.com/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => 'c1',
            'redirect_uri' => self::REDIRECT,
            'client_id' => 'myapp-desktop',
            'code_verifier' => 'v1',
            'resource' => 'https://api.example.com',
        ]]], $server->sent);
        self::assertNull(Session::get('noirapi_sign_in', 'browser'), 'finished once');
        $this->expectExceptionObject(new SignInError('invalid_request', 'No sign-in is waiting'));
        $signIn->finish(['code' => 'c1', 'state' => 's1', 'redirect_uri' => self::REDIRECT]);
    }

    public function testForeignAnswersNeverReachServer(): void
    {
        $server = new FakeTransport();
        $signIn = new BrowserSignIn(self::config(), $server);
        $pending = ['state' => 's1', 'verifier' => 'v1'];
        $cases = [
            'invalid_request' => [['code' => 'c', 'state' => 'other', 'redirect_uri' => self::REDIRECT], $pending],
            'access_denied' => [['error' => 'access_denied', 'state' => 's1'], $pending],
            'timeout' => [['error' => 'timeout', 'state' => 's1'], $pending],
            'invalid_request ' => [['code' => 'c', 'state' => 's1', 'redirect_uri' => 'https://evil.example.com/cb'], $pending],
            'invalid_request  ' => [['code' => 'c', 'state' => 's1', 'redirect_uri' => self::REDIRECT], null],
        ];
        foreach ($cases as $expected => [$query, $waiting]) {
            try {
                $signIn->complete($query, $waiting, 0);
                self::fail("accepted for $expected");
            } catch (SignInError $error) {
                self::assertSame(trim($expected), $error->error);
            }
        }
        self::assertSame([], $server->sent);
    }

    public function testTheServersRefusalComesBackAsItsError(): void
    {
        $server = new FakeTransport()->answer(400, ['error' => 'invalid_grant', 'error_description' => 'The code is unknown']);
        try {
            new BrowserSignIn(self::config(), $server)->complete(
                ['code' => 'c', 'state' => 's1', 'redirect_uri' => self::REDIRECT],
                ['state' => 's1', 'verifier' => 'v'],
                0,
            );
            self::fail('no error');
        } catch (SignInError $error) {
            self::assertSame('invalid_grant', $error->error);
            self::assertSame('invalid_grant: The code is unknown', $error->getMessage());
        }
    }

    public function testTheConfigChoosesTheFlow(): void
    {
        self::assertInstanceOf(BrowserSignIn::class, self::flow('browser'));
        self::assertInstanceOf(DeviceSignIn::class, self::flow('device'));
    }

    private static function flow(string $flow): BrowserSignIn|DeviceSignIn
    {
        $config = self::config($flow);
        Config::set('sign_in', [
            'flow' => $config->flow,
            'client_id' => $config->clientId,
            'authorize_url' => $config->authorizeUrl,
            'token_url' => $config->tokenUrl,
            'device_url' => $config->deviceUrl,
        ]);

        return SignIn::fromConfig(new FakeTransport());
    }
}
