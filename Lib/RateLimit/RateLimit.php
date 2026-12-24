<?php

declare(strict_types=1);

namespace Noirapi\Lib\RateLimit;

use Noirapi\Config;
use Noirapi\Exceptions\ConfigException;
use Noirapi\Lib\RateLimit\Store\PdoRateLimitStore;
use RateLimit\Rate;

use function is_array;
use function is_int;
use function is_string;

/**
 * Named limiters from config, on nikolaposa/rate-limit:
 *
 *     rate_limiter:
 *         storage: apcu          # apcu | memcached | pdo | sqlite | memory (default: apcu when loaded, else a SQLite file in
 *                                # temp/; under the command line, Swoole included, memory)
 *         memcached: 'localhost:11211'
 *         connection: mysql      # pdo: which `db` entry to use (default: the first)
 *         table: rate_limits     # pdo
 *         prefix: 'rl:'
 *
 *     rate_limits:
 *         login:  {limit: 5, per: 60, block_after: 5, block_for: 900}
 *         api:    {limit: 100, per: minute}      # per: seconds, or second | minute | hour | day
 *
 * `login`, `login_email`, `magic_link`, `totp`, `oauth_device` and `oauth_register` have built-in defaults (DEFAULTS);
 * other names must be configured.
 *
 *     RateLimit::for('login')->check($request->clientIp);   // throws TooManyRequestsException
 *     $result = RateLimit::for('api')->hit($token);         // Result, never throws
 *
 * `memory` only lasts one PHP process: use it for tests and Swoole, not for PHP-FPM.
 *
 * @psalm-api
 */
final class RateLimit
{
    public const array DEFAULTS = [
        'login'        => ['limit' => 5, 'per' => 60, 'block_after' => 5, 'block_for' => 900],
        'login_email'  => ['limit' => 20, 'per' => 900],
        'magic_link'   => ['limit' => 3, 'per' => 900],
        // A long window and no burst: 5 a minute would allow 7200 guesses a day at a code of 6 digits.
        'totp'         => ['limit' => 5, 'per' => 900],
        // OAuth device flow: user codes looked up per client IP (DeviceApproval::pending()).
        'oauth_device' => ['limit' => 10, 'per' => 600],
        // OAuth dynamic registration: anyone may write a row. Per client IP, which a hosted app's users may share.
        'oauth_register' => ['limit' => 60, 'per' => 3600],
    ];

    private const array PERIODS = ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400];

    /** @var array<string, Limiter> */
    private static array $limiters = [];

    /**
     * @throws ConfigException when $name is neither configured nor a built-in default
     */
    public static function for(string $name): Limiter
    {
        return self::$limiters[$name] ??= self::build($name);
    }

    /**
     * The key to count client $address by. An IPv6 client has a whole /64 and could take a new address for each
     * request, so those count together; an IPv4 address written as IPv6 counts as IPv4.
     *
     * @psalm-pure
     */
    public static function network(string $address): string
    {
        $packed = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($address);
        if ($packed === false) {
            return $address;
        }
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * Forgets every limiter and store (tests, config reloads).
     */
    public static function reset(): void
    {
        self::$limiters = [];
        Storage::reset();
        Limiter::$recent = [];
    }

    /**
     * Uses $store for the `pdo` storage instead of building one (tests, custom connections).
     */
    public static function usePdoStore(PdoRateLimitStore $store): void
    {
        self::reset();
        Storage::usePdoStore($store);
    }

    /**
     * @throws ConfigException
     */
    private static function build(string $name): Limiter
    {
        $config = Config::get('rate_limits.' . $name) ?? self::DEFAULTS[$name] ?? null;
        if (! is_array($config)) {
            throw new ConfigException("Rate limit '$name' is not configured (rate_limits.$name)");
        }

        $limit = $config['limit'] ?? null;
        if (! is_int($limit) || $limit < 1) {
            throw new ConfigException("rate_limits.$name.limit must be a positive integer");
        }

        $backend = Storage::backend();
        $counter = $backend->limiter(Rate::custom($limit, self::seconds($config['per'] ?? 60, $name)));

        $blockAfter = $config['block_after'] ?? null;
        $blockFor = $config['block_for'] ?? null;
        if (is_int($blockAfter) && $blockAfter > 0 && is_int($blockFor) && $blockFor > 0) {
            $violations = $backend->limiter(Rate::custom($blockAfter, $blockFor));

            return new Limiter($name, $counter, $violations, $backend->blocks(), $blockFor, $backend->clock());
        }

        return new Limiter($name, $counter);
    }

    /**
     * @throws ConfigException
     *
     * @psalm-pure
     */
    private static function seconds(mixed $per, string $name): int
    {
        $seconds = is_string($per) ? self::PERIODS[strtolower($per)] ?? null : $per;

        if (! is_int($seconds) || $seconds < 1) {
            throw new ConfigException("rate_limits.$name.per must be seconds or second|minute|hour|day");
        }

        return $seconds;
    }
}
