<?php

declare(strict_types=1);

namespace Noirapi\Lib\Http;

/**
 * The Set-Cookie headers for a Response's cookies.
 *
 * A cookie goes to this host only, unless the config names a `cookie_domain`: with a domain, every subdomain gets it
 * too, also one that somebody else runs. Up to 2.17 the host was always sent as the domain. Browsers keep both forms side by
 * side, so the old one is deleted along: otherwise a sign-out would leave an old "remember me" cookie alive.
 */
final class Cookies
{
    /**
     * What to pass to setcookie(), in this order.
     *
     * @param array<array-key, array{key: string, value: string, expire: int, secure: bool, httponly: bool, samesite: string}> $cookies
     * @return list<array{string, string, array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string}}>
     *
     * @psalm-pure
     */
    public static function arguments(array $cookies, bool $https, string $host, ?string $domain): array
    {
        $host = (string) preg_replace('/:\d+$/D', '', $host);
        $calls = [];
        foreach ($cookies as $cookie) {
            $options = [
                'expires'  => $cookie['expire'],
                'path'     => '/',
                'domain'   => $domain ?? '',
                'secure'   => $https && $cookie['secure'],
                'httponly' => $cookie['httponly'],
                'samesite' => $cookie['samesite'],
            ];
            if ($options['domain'] === '' && preg_match('/^[A-Za-z0-9.-]+$/D', $host) === 1) {
                // first: for `localhost` or an address, both forms are one cookie, and the last header counts
                $calls[] = [$cookie['key'], '', ['expires' => 1, 'domain' => $host] + $options];
            }
            $calls[] = [$cookie['key'], $cookie['value'], $options];
        }

        return $calls;
    }
}
