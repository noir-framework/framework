<?php

declare(strict_types=1);

namespace Noirapi\Tests\SignIn;

use Noirapi\Exceptions\ConfigException;
use Noirapi\Lib\SignIn\SignInConfig;
use Noirapi\Lib\SignIn\TokenRefresh;
use Noirapi\Lib\SignIn\Tokens;
use Noirapi\Lib\SignIn\TokenStore;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;

final class TokenStoreTest extends TestCase
{
    private string $dir;

    #[Before]
    public function makeDir(): void
    {
        $this->dir = sys_get_temp_dir() . '/noirapi-tokens-' . bin2hex(random_bytes(4));
    }

    #[After]
    public function removeDir(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTokensAreSealedForThisKey(): void
    {
        $file = $this->dir . '/data/sign-in.tokens';
        $store = new TokenStore($file, str_repeat('k', 32));
        self::assertNull($store->load(), 'signed out');

        $store->save(new Tokens('access-1', 'refresh-1', 1700, 'openid'));
        $loaded = $store->load();
        self::assertSame(['access-1', 'refresh-1', 1700, 'openid'], [$loaded?->accessToken, $loaded?->refreshToken, $loaded?->expiresAt, $loaded?->scope]);
        self::assertStringNotContainsString('access-1', (string) file_get_contents($file), 'sealed, not plain');
        self::assertSame([$file], glob($this->dir . '/data/*'), 'no temporary file left');

        self::assertNull(new TokenStore($file, str_repeat('x', 32))->load(), 'another install\'s key');
        $bytes = (string) base64_decode((string) file_get_contents($file));
        $bytes[30] = $bytes[30] === 'a' ? 'b' : 'a';
        file_put_contents($file, base64_encode($bytes));
        self::assertNull($store->load(), 'changed bytes');

        $store->clear();
        self::assertFileDoesNotExist($file);
    }

    public function testAShortSecretIsRefused(): void
    {
        $this->expectException(ConfigException::class);
        new TokenStore($this->dir . '/t', 'short');
    }

    public function testRefreshKeepsOldTokenUnlessRotated(): void
    {
        $config = SignInConfig::fromArray(['client_id' => 'myapp-desktop', 'token_url' => 'https://id.example.com/oauth/token', 'authorize_url' => 'https://id.example.com/oauth/authorize']);
        $old = new Tokens('a0', 'r0', 0);

        $rotating = new FakeTransport()->answer(200, ['access_token' => 'a1', 'refresh_token' => 'r1', 'expires_in' => 60]);
        $fresh = new TokenRefresh($config, $rotating)->refresh($old, 100);
        self::assertSame(['a1', 'r1', 160], [$fresh->accessToken, $fresh->refreshToken, $fresh->expiresAt]);
        self::assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'r0', 'client_id' => 'myapp-desktop'], $rotating->sent[0][1]);

        $keeping = new FakeTransport()->answer(200, ['access_token' => 'a2', 'expires_in' => 60]);
        self::assertSame('r0', new TokenRefresh($config, $keeping)->refresh($old, 100)->refreshToken);
        self::assertTrue($fresh->expired(140), '30 s early');
    }
}
