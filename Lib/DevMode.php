<?php

declare(strict_types=1);

namespace Noirapi\Lib;

use Noirapi\Config;
use Noirapi\Lib\Http\IpRange;

/**
 * Dev mode is on with `dev: true`, or when the client address is listed in `dev_ips`
 * (addresses or CIDR ranges). Anything else is off. Use Config::isDev().
 *
 * With the environment variable `NOIRAPI_RELEASE=1` it is always off, whatever the config says. The desktop shell
 * sets it in its release builds: there every request comes from 127.0.0.1, so a `dev_ips` or `dev: true` left in a
 * shipped config would show the user Tracy's bar and full error pages. A server can set it too.
 *
 * @psalm-api
 */
final class DevMode
{
    /** Set to `1`: a release build, dev mode off whatever the config says. */
    public const RELEASE_ENV = 'NOIRAPI_RELEASE';

    /**
     * @param string|null $clientIp the resolved client address (Request::$clientIp)
     */
    public static function enabled(?string $clientIp = null): bool
    {
        if (self::isRelease()) {
            return false;
        }

        if (Config::get('dev') === true) {
            return true;
        }

        $devIps = Config::get('dev_ips');
        if ($clientIp === null || $clientIp === '' || ! is_array($devIps)) {
            return false;
        }

        return IpRange::matchesAny($clientIp, $devIps);
    }

    /**
     * Whether this is a release build (`NOIRAPI_RELEASE=1`), where dev mode is always off.
     */
    public static function isRelease(): bool
    {
        return getenv(self::RELEASE_ENV) === '1';
    }
}
