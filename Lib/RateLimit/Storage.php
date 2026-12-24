<?php

declare(strict_types=1);

namespace Noirapi\Lib\RateLimit;

use Noirapi\Config;
use Noirapi\Exceptions\ConfigException;
use Noirapi\Lib\Db\SqliteSetup;
use Noirapi\Lib\Model;
use Noirapi\Lib\RateLimit\Backend\ApcuBackend;
use Noirapi\Lib\RateLimit\Backend\Backend;
use Noirapi\Lib\RateLimit\Backend\MemcachedBackend;
use Noirapi\Lib\RateLimit\Backend\MemoryBackend;
use Noirapi\Lib\RateLimit\Backend\PdoBackend;
use Noirapi\Lib\RateLimit\Store\PdoRateLimitStore;
use PDO;
use Tracy\Debugger;
use Tracy\ILogger;

use function is_string;

/**
 * The configured `rate_limiter` backend (see RateLimit), built once per process.
 *
 * @internal
 */
final class Storage
{
    private static ?Backend $backend = null;
    private static ?PdoRateLimitStore $pdoStore = null;

    /**
     */
    public static function reset(): void
    {
        self::$backend = null;
        self::$pdoStore = null;
    }

    /**
     * Uses $store for the `pdo` storage, and makes `pdo` the default (tests, custom connections).
     */
    public static function usePdoStore(PdoRateLimitStore $store): void
    {
        self::$backend = null;
        self::$pdoStore = $store;
    }

    /**
     * @throws ConfigException
     */
    public static function backend(): Backend
    {
        if (self::$backend !== null) {
            return self::$backend;
        }

        $prefix = Config::get('rate_limiter.prefix');
        $prefix = is_string($prefix) ? $prefix : 'rl:';

        return self::$backend = match (self::storage()) {
            'apcu' => new ApcuBackend($prefix),
            'memcached' => new MemcachedBackend(self::string('rate_limiter.memcached', 'localhost:11211'), $prefix),
            'pdo' => new PdoBackend(self::pdoStore(), $prefix),
            'sqlite' => new PdoBackend(self::sqliteStore(Config::getTemp() . '/rate-limits.sqlite'), $prefix),
            default => new MemoryBackend(),
        };
    }

    /**
     * @throws ConfigException
     */
    private static function storage(): string
    {
        $storage = Config::get('rate_limiter.storage');
        if ($storage === null) {
            $storage = self::$pdoStore !== null ? 'pdo' : self::automatic(PHP_SAPI);
            if ($storage === 'memory' && PHP_SAPI !== 'cli') {
                // Counters in process memory reset with every PHP-FPM worker and request: no limit is enforced.
                Debugger::log(
                    'rate_limiter.storage is not set, and neither apcu nor pdo_sqlite is loaded, so rate limits are '
                    . 'kept in process memory and never block anything under ' . PHP_SAPI . '; set '
                    . 'rate_limiter.storage to pdo, apcu or memcached',
                    ILogger::WARNING
                );
            }

            return $storage;
        }

        if (! in_array($storage, ['apcu', 'memcached', 'pdo', 'sqlite', 'memory'], true)) {
            throw new ConfigException('rate_limiter.storage must be apcu, memcached, pdo, sqlite or memory');
        }

        return $storage;
    }

    /**
     * The storage without a `rate_limiter.storage` in the config: APCu, else a SQLite file of this server (`sqlite`).
     * A command line process, Swoole included, keeps its counters in memory.
     *
     * @psalm-mutation-free
     */
    public static function automatic(string $sapi): string
    {
        return match (true) {
            extension_loaded('apcu') => 'apcu',
            $sapi !== 'cli' && extension_loaded('pdo_sqlite') => 'sqlite',
            default => 'memory',
        };
    }

    /**
     * Counters in $file, for one server without APCu.
     */
    public static function sqliteStore(string $file): PdoRateLimitStore
    {
        $connection = null;

        return new PdoRateLimitStore(static function () use ($file, &$connection): PDO {
            if ($connection === null) {
                $connection = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                // a lost counter after a power cut is no harm, a slow disk write at each request is
                SqliteSetup::pragmas($connection, ['busy_timeout' => 5000, 'journal_mode' => 'wal', 'synchronous' => 'off']);
            }

            return $connection;
        });
    }

    private static function pdoStore(): PdoRateLimitStore
    {
        if (self::$pdoStore === null) {
            $connection = Config::get('rate_limiter.connection');
            $pdo = static function () use ($connection): PDO {
                $model = new Model(is_string($connection) ? $connection : null);

                return $model->db->getConnection()->getPDO();
            };
            self::$pdoStore = new PdoRateLimitStore($pdo(...), self::string('rate_limiter.table', 'rate_limits'));
        }

        return self::$pdoStore;
    }

    /**
     */
    private static function string(string $key, string $default): string
    {
        $value = Config::get($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
