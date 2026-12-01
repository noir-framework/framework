<?php

declare(strict_types=1);

namespace Noirapi\Tests\SignIn;

use Noirapi\Lib\Session;
use Noirapi\Lib\SignIn\DeviceSignIn;
use Noirapi\Lib\SignIn\SignInConfig;
use Noirapi\Lib\SignIn\SignInError;
use Noirapi\Lib\SignIn\Tokens;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;

final class DeviceSignInTest extends TestCase
{
    #[After]
    public function forgetTheSession(): void
    {
        $_SESSION = [];
    }

    private static function signIn(FakeTransport $server): DeviceSignIn
    {
        return new DeviceSignIn(SignInConfig::fromArray([
            'flow' => 'device',
            'client_id' => 'myapp-desktop',
            'token_url' => 'https://id.example.com/oauth/token',
            'device_url' => 'https://id.example.com/oauth/device',
            'scope' => 'openid offline_access',
        ]), $server);
    }

    /**
     * @return array<string, mixed>
     */
    private static function code(): array
    {
        return [
            'device_code' => 'd1',
            'user_code' => 'BCDF-GHJK',
            'verification_uri' => 'https://id.example.com/device',
            'verification_uri_complete' => 'https://id.example.com/device?user_code=BCDFGHJK',
            'expires_in' => 600,
            'interval' => 5,
        ];
    }

    public function testPageGetsCodeSessionKeepsDevice(): void
    {
        $server = new FakeTransport()->answer(200, self::code());
        $shown = self::signIn($server)->start(1000);

        self::assertSame([
            'user_code' => 'BCDF-GHJK',
            'verification_uri' => 'https://id.example.com/device',
            'verification_uri_complete' => 'https://id.example.com/device?user_code=BCDFGHJK',
            'expires_in' => 600,
        ], $shown);
        self::assertArrayNotHasKey('device_code', $shown, 'never in the page');
        self::assertSame(['device_code' => 'd1', 'interval' => 5, 'expires_at' => 1600, 'next_at' => 1000], Session::get('noirapi_sign_in', 'device'));
        self::assertSame([['https://id.example.com/oauth/device', ['client_id' => 'myapp-desktop', 'scope' => 'openid offline_access']]], $server->sent);
    }

    public function testPollingWaitsThenGetsTokens(): void
    {
        $server = new FakeTransport()
            ->answer(200, self::code())
            ->answer(400, ['error' => 'authorization_pending'])
            ->answer(400, ['error' => 'slow_down'])
            ->answer(200, ['access_token' => 'a1', 'refresh_token' => 'r1', 'expires_in' => 300]);
        $signIn = self::signIn($server);
        $signIn->start(1000);

        self::assertSame(5, $signIn->poll(1000), 'pending: the interval');
        self::assertSame(3, $signIn->poll(1002), 'too soon: no request, the rest of the wait');
        self::assertSame(10, $signIn->poll(1005), 'slow_down: 5 s more');
        $tokens = $signIn->poll(1015);

        self::assertInstanceOf(Tokens::class, $tokens);
        self::assertSame(['a1', 'r1', 1315], [$tokens->accessToken, $tokens->refreshToken, $tokens->expiresAt]);
        self::assertCount(4, $server->sent, 'the early poll asked nothing');
        self::assertSame([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'device_code' => 'd1',
            'client_id' => 'myapp-desktop',
        ], $server->sent[1][1]);
        self::assertNull(Session::get('noirapi_sign_in', 'device'), 'done once');
    }

    public function testARefusalOrAnExpiredCodeEndsIt(): void
    {
        $server = new FakeTransport()->answer(200, self::code())->answer(400, ['error' => 'access_denied']);
        $signIn = self::signIn($server);
        $signIn->start(1000);
        try {
            $signIn->poll(1000);
            self::fail('no error');
        } catch (SignInError $error) {
            self::assertSame('access_denied', $error->error);
        }
        self::assertNull(Session::get('noirapi_sign_in', 'device'));

        $this->expectExceptionObject(new SignInError('expired_token', 'The code has expired: start again'));
        self::signIn(new FakeTransport())->check(['device_code' => 'd1', 'interval' => 5, 'expires_at' => 1600, 'next_at' => 0], 1600);
    }

    public function testAnAnswerWithoutACodeIsRefused(): void
    {
        $this->expectException(SignInError::class);
        self::signIn(new FakeTransport()->answer(200, ['user_code' => 'X']))->start();
    }
}
