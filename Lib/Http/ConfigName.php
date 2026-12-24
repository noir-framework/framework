<?php

declare(strict_types=1);

namespace Noirapi\Lib\Http;

use Noirapi\Config;
use RuntimeException;

use function is_string;

/**
 * Which config the Kernel loads: the CONFIG environment variable, else the virtual host's name, else `default`.
 *
 * Many web servers take SERVER_NAME from the client's Host header, so without CONFIG the client chooses. Then a config
 * with `dev: true` is in development mode only for clients on this machine or its private network (allowsDev()).
 */
final readonly class ConfigName
{
    /**
     * @psalm-mutation-free
     */
    private function __construct(public string $name, private bool $byHost)
    {
    }

    /**
     * @throws RuntimeException for a host name no config can have, or without any name and default config
     */
    public static function detect(): self
    {
        $config = getenv('CONFIG');
        if (is_string($config) && $config !== '') {
            return new self($config, false);
        }

        /** @var mixed $host */
        $host = is_string($config) ? '' : ($_SERVER['SERVER_NAME'] ?? $_SERVER['HTTP_HOST'] ?? '');
        if (! is_string($host) || preg_match('/^(?!.*\.\.)[A-Za-z0-9._:\[\]-]*$/D', $host) !== 1) {
            throw new RuntimeException('The host name is not one a config can be named after');
        }
        if ($host !== '') {
            return new self($host, true);
        }
        if (! Config::defaultConfigAvailable()) {
            throw new RuntimeException('CONFIG environment must be set');
        }

        return new self('default', false);
    }

    /**
     * Whether `dev: true` in this config counts for the client of this request; others need `dev_ips` or CONFIG. A
     * forwarding header that no trusted proxy explains means a proxy stands between, and the address is the proxy's.
     */
    public function allowsDev(): bool
    {
        if (! $this->byHost) {
            return true;
        }

        $headers = Headers::fromServer($_SERVER);
        $peer = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '';
        $client = TrustedProxies::fromConfig()->clientIp($peer, $headers);
        $forwarded = array_any(
            ['X-Forwarded-For', 'Forwarded', 'X-Real-IP', 'CF-Connecting-IP'],
            static fn (string $name): bool => Headers::find($headers, $name) !== null,
        );

        return ! PublicAddress::isPublic($client) && ! ($forwarded && $client === $peer);
    }
}
