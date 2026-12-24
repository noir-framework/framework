<?php

declare(strict_types=1);

namespace Noirapi\Tests\Auth;

use Noirapi\Auth\AuthMethod;
use Noirapi\Auth\KnownDevices;
use Noirapi\Auth\Providers\PasswordProvider;
use Noirapi\Auth\Providers\TotpProvider;
use Noirapi\Config;
use Noirapi\Exceptions\TooManyRequestsException;
use Noirapi\Lib\RateLimit\RateLimit;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RobThree\Auth\Providers\Qr\BaconQrCodeProvider;
use RobThree\Auth\TwoFactorAuth;

final class ThrottledProvidersTest extends TestCase
{
    #[Before]
    #[After]
    public function reset(): void
    {
        Config::set('rate_limiter', ['storage' => 'memory']);
        Config::set('rate_limits', null);
        Config::set('app_secret_key', null);
        RateLimit::reset();
    }

    private static function passwords(): PasswordProvider
    {
        $hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);

        return new PasswordProvider(static fn (string $email): ?array => $email === 'ann@b.test'
            ? ['password' => $hash, 'name' => 'Ann', 'avatar_url' => null]
            : null);
    }

    public function testPasswordVerify(): void
    {
        $provider = self::passwords();

        $result = $provider->verify('ann@b.test', 'secret');
        self::assertNotNull($result);
        self::assertSame(AuthMethod::Password, $result->method);
        self::assertSame('Ann', $result->name);
        self::assertNull($provider->verify('ann@b.test', 'wrong'));
        self::assertNull($provider->verify('nobody@b.test', 'secret'));
    }

    public function testAnAccountWithoutAPasswordRefusesAll(): void
    {
        $provider = new PasswordProvider(static fn (): array => ['password' => '', 'name' => null, 'avatar_url' => null]);

        self::assertNull($provider->verify('ann@b.test', ''));
    }

    /**
     * A database that takes `é` for `e` finds one account by many spellings: they share its limit.
     */
    public function testSpellingsOfOneEmailShareTheLimit(): void
    {
        Config::set('rate_limits', ['login_email' => ['limit' => 2, 'per' => 86400]]);
        $account = ['password' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]), 'name' => null, 'avatar_url' => null];
        $provider = new PasswordProvider(static fn (): array => $account);

        $provider->verifyThrottled('ánn@b.test', 'x', '192.0.2.1');
        $provider->verifyThrottled('ànn@b.test', 'x', '192.0.2.2');
        $this->expectException(TooManyRequestsException::class);
        $provider->verifyThrottled('ânn@b.test', 'x', '192.0.2.3');
    }

    public function testAnIpv6NetworkIsOneClient(): void
    {
        Config::set('rate_limits', ['login' => ['limit' => 2, 'per' => 86400]]);

        self::passwords()->verifyThrottled('a@b.test', 'x', '2001:db8:1:2::1');
        self::passwords()->verifyThrottled('b@b.test', 'x', '2001:db8:1:2:ffff::2');
        self::passwords()->verifyThrottled('b@b.test', 'x', '2001:db8:1:3::1');
        $this->expectException(TooManyRequestsException::class);
        self::passwords()->verifyThrottled('c@b.test', 'x', '2001:db8:1:2::3');
    }

    public function testTotpRefusesAnEmptySecret(): void
    {
        $totp = new TotpProvider('App');
        $code = new TwoFactorAuth(new BaconQrCodeProvider(format: 'svg'), 'App')->getCode('');

        self::assertFalse($totp->verify('', $code));
        self::assertNull($totp->verifyOnce('', $code, 'user:1', null));
    }

    public function testTotpDefaultLimitHasNoSteadyRate(): void
    {
        $limit = RateLimit::DEFAULTS['totp'];

        self::assertLessThanOrEqual(1000, $limit['limit'] * 86400 / $limit['per'], 'guesses a day');
    }

    public function testUnknownEmailsCostAsMuchAsRealHashes(): void
    {
        // the dummy must keep up with PHP's default, or the response time tells unknown e-mails apart
        self::assertSame(
            password_get_info(password_hash('x', PASSWORD_DEFAULT))['options'],
            password_get_info(PasswordProvider::DUMMY_HASH)['options'],
        );
        self::assertFalse(password_verify('', PasswordProvider::DUMMY_HASH));
    }

    public function testAnOldHashIsRenewed(): void
    {
        $stored = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);
        $renewed = [];
        $provider = new PasswordProvider(
            static function (string $email) use (&$stored): array {
                return ['password' => $stored, 'name' => $email, 'avatar_url' => null];
            },
            rehash: static function (string $email, string $hash) use (&$stored, &$renewed): void {
                $stored = $hash;
                $renewed[] = $email;
            },
            algorithm: PASSWORD_BCRYPT,
            options: ['cost' => 5],
        );

        self::assertNull($provider->verify('ann@b.test', 'wrong'));
        self::assertSame([], $renewed, 'only a correct password renews the hash');
        self::assertNotNull($provider->verify('ann@b.test', 'secret'));
        self::assertNotNull($provider->verify('ann@b.test', 'secret'));
        self::assertSame(['ann@b.test'], $renewed);
        self::assertSame(5, password_get_info($stored)['options']['cost']);
    }

    public function testThrottledPerEmailEverywhere(): void
    {
        Config::set('rate_limits', ['login_email' => ['limit' => 2, 'per' => 60]]);
        $provider = self::passwords();

        self::assertNull($provider->verifyThrottled('ann@b.test', 'x', '1.1.1.1'));
        self::assertNotNull($provider->verifyThrottled('ann@b.test', 'secret', '2.2.2.2'));

        $this->expectException(TooManyRequestsException::class);
        $provider->verifyThrottled('ANN@b.test', 'secret', '3.3.3.3');
    }

    public function testThrottledPerEmailAndAddress(): void
    {
        Config::set('rate_limits', ['login' => ['limit' => 2, 'per' => 86400]]);
        $provider = self::passwords();

        $provider->verifyThrottled('ann@b.test', 'x', '1.1.1.1');
        $provider->verifyThrottled('ann@b.test', 'x', '1.1.1.1');
        // the same e-mail from another address is not refused with it
        self::assertNotNull($provider->verifyThrottled('ann@b.test', 'secret', '2.2.2.2'));

        $this->expectException(TooManyRequestsException::class);
        $provider->verifyThrottled('ann@b.test', 'secret', '1.1.1.1');
    }

    public function testPasswordThrottledPerIp(): void
    {
        Config::set('rate_limits', ['login' => ['limit' => 2, 'per' => 86400]]);
        $provider = self::passwords();

        $provider->verifyThrottled('a@b.test', 'x', '1.1.1.1');
        $provider->verifyThrottled('b@b.test', 'x', '1.1.1.1');

        $this->expectException(TooManyRequestsException::class);
        $provider->verifyThrottled('c@b.test', 'x', '1.1.1.1');
    }

    public function testStrangersCannotLockTheOwnerOut(): void
    {
        Config::set('app_secret_key', 'test-key');
        $provider = self::passwords();
        $device = KnownDevices::add(null, 'ann@b.test');

        // guessing from ever new addresses uses up the e-mail's limit ...
        $refused = 0;
        for ($i = 1; $i <= 25; $i++) {
            try {
                $provider->verifyThrottled('ann@b.test', 'guess', '203.0.113.' . $i);
            } catch (TooManyRequestsException) {
                $refused++;
            }
        }

        self::assertSame(5, $refused);
        // ... for everyone but a browser that signed in as ann before
        self::assertNotNull($provider->verifyThrottled('ann@b.test', 'secret', '192.0.2.1', $device));
        // the cookie of another e-mail does not help
        $this->expectException(TooManyRequestsException::class);
        $provider->verifyThrottled('ann@b.test', 'secret', '192.0.2.1', KnownDevices::add(null, 'bob@b.test'));
    }

    public function testTotp(): void
    {
        $provider = new TotpProvider('Noir');
        $secret = $provider->createSecret();
        $code = new TwoFactorAuth(new BaconQrCodeProvider(), 'Noir')->getCode($secret);

        self::assertTrue($provider->verify($secret, $code));
        self::assertFalse($provider->verify($secret, '000000') && $code !== '000000');
        self::assertStringStartsWith('data:image/', $provider->getQRCodeUri('ann@b.test', $secret));

        Config::set('rate_limits', ['totp' => ['limit' => 1, 'per' => 86400]]);
        RateLimit::reset();
        self::assertTrue($provider->verifyThrottled($secret, $code, 'user:1'));

        $this->expectException(TooManyRequestsException::class);
        $provider->verifyThrottled($secret, $code, 'user:1');
    }

    public function testATotpCodeWorksOnce(): void
    {
        Config::set('rate_limits', ['totp' => ['limit' => 20, 'per' => 60]]);
        $totp = new TotpProvider('App');
        $tfa = new TwoFactorAuth(new BaconQrCodeProvider(format: 'svg'), 'App');
        $secret = $totp->createSecret();
        $now = time();

        $step = $totp->verifyOnce($secret, $tfa->getCode($secret, $now), 'user:1', null);
        self::assertNotNull($step);
        self::assertEqualsWithDelta(intdiv($now, 30), $step, 1);
        self::assertTrue($totp->verify($secret, $tfa->getCode($secret, $now)), 'verify() keeps no state');
        self::assertNull($totp->verifyOnce($secret, $tfa->getCode($secret, $now), 'user:1', $step), 'used');
        self::assertNull($totp->verifyOnce($secret, $tfa->getCode($secret, $now - 30), 'user:1', $step), 'older');
        self::assertSame($step + 1, $totp->verifyOnce($secret, $tfa->getCode($secret, $now + 30), 'user:1', $step));
        self::assertNull($totp->verifyOnce($secret, 'wrong', 'user:1', null));
    }

    public function testVerifyOnceIsRateLimited(): void
    {
        Config::set('rate_limits', ['totp' => ['limit' => 1, 'per' => 86400]]);
        $totp = new TotpProvider('App');
        $secret = $totp->createSecret();
        $totp->verifyOnce($secret, 'wrong', 'user:1', null);

        $this->expectException(TooManyRequestsException::class);
        $totp->verifyOnce($secret, 'wrong', 'user:1', null);
    }
}
