<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use Noirapi\Lib\Mcp\OAuth\MemoryStore;
use Noirapi\Lib\Mcp\OAuth\RefreshToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RefreshToken::class)]
#[CoversClass(MemoryStore::class)]
final class RefreshTokenTest extends TestCase
{
    public function testHashesOfAConnectionStartTheSame(): void
    {
        $first = RefreshToken::next();
        $second = RefreshToken::next($first);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $second);
        self::assertNotSame($first, $second);
        self::assertStringStartsWith(RefreshToken::family($first), RefreshToken::hash($second));
        self::assertNotSame(RefreshToken::hash($first), RefreshToken::hash($second));
        self::assertNotSame(RefreshToken::family($first), RefreshToken::family(RefreshToken::next()));
        self::assertStringNotContainsString(substr($first, 0, 32), RefreshToken::hash($first), 'only hashes are kept');
    }

    public function testMemoryStoreEndsAReusedConnection(): void
    {
        $store = new MemoryStore();
        $token = RefreshToken::next();
        $store->createGrant(1, '42', 's', 'r', 'a1', RefreshToken::hash($token), 3600, 86_400);
        $family = RefreshToken::family(RefreshToken::next($token));

        self::assertFalse($store->endReused($family, 1, time() + 86_000), 'replaced just now');
        self::assertFalse($store->endReused($family, 2, time() + 90_000), 'another app');
        self::assertFalse($store->endReused(RefreshToken::family(RefreshToken::next()), 1, time() + 90_000));
        self::assertTrue($store->endReused($family, 1, time() + 90_000));
        self::assertSame([], $store->grants('42'));
    }
}
