<?php

declare(strict_types=1);

namespace Noirapi\Tests\Http;

use Noirapi\Lib\Http\Cookies;
use Noirapi\Lib\Response;
use PHPUnit\Framework\TestCase;

final class CookiesTest extends TestCase
{
    /**
     * @return list<array{string, string, string, int}> name, value, domain, expiry
     */
    private static function sent(Response $response, string $host, ?string $domain): array
    {
        return array_map(
            static fn (array $call): array => [$call[0], $call[1], $call[2]['domain'], $call[2]['expires']],
            Cookies::arguments($response->getCookies(), true, $host, $domain),
        );
    }

    /**
     * With a domain, every subdomain gets the cookie. The form with one, which older versions sent, goes away.
     */
    public function testACookieIsForThisHostOnly(): void
    {
        $response = new Response()->addCookie('remember', 'token', 2_000_000_000);

        self::assertSame(
            [['remember', '', 'app.test', 1], ['remember', 'token', '', 2_000_000_000]],
            self::sent($response, 'app.test:8443', null),
        );
    }

    public function testClearingRemovesTheOldFormToo(): void
    {
        $domains = array_column(self::sent(new Response()->clearCookie('remember'), 'app.test', null), 2);

        self::assertSame(['app.test', ''], $domains);
    }

    public function testCookieDomain(): void
    {
        $response = new Response()->addCookie('a', 'b', 0);

        self::assertSame([['a', 'b', '.app.test', 0]], self::sent($response, 'www.app.test', '.app.test'));
    }

    public function testAMalformedHostIsNotSent(): void
    {
        $response = new Response()->addCookie('a', 'b', 0);

        self::assertSame([['a', 'b', '', 0]], self::sent($response, 'app.test; x', null));
    }

    public function testSecureFollowsTheConnection(): void
    {
        $cookies = new Response()->addCookie('a', 'b')->getCookies();

        self::assertTrue(Cookies::arguments($cookies, true, '', null)[0][2]['secure']);
        self::assertFalse(Cookies::arguments($cookies, false, '', null)[0][2]['secure']);
        self::assertTrue(Cookies::arguments($cookies, false, '', null)[0][2]['httponly']);
    }
}
