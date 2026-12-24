<?php

declare(strict_types=1);

namespace Noirapi\Lib\Http;

use Noirapi\Config;

use function array_filter;
use function array_values;
use function is_array;
use function is_string;
use function preg_match;
use function preg_replace;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * The hosts the site answers for (config `trusted_hosts`: `example.com`, or `*.example.com` for its subdomains). The
 * Host header is the client's to choose, and links built from it would lead wherever it says. An empty list allows
 * every host. Ports are not compared.
 */
final readonly class TrustedHosts
{
    /**
     * @param list<string> $hosts
     *
     * @psalm-mutation-free
     */
    public function __construct(private array $hosts = [])
    {
    }

    public static function fromConfig(): self
    {
        /** @var mixed $hosts a config value */
        $hosts = Config::get('trusted_hosts');

        return new self(is_array($hosts) ? array_values(array_filter($hosts, is_string(...))) : []);
    }

    /**
     * Whether $entry can be listed: a host name or address, or `*.` and a host name, without scheme, port or path.
     *
     * @psalm-pure
     */
    public static function valid(mixed $entry): bool
    {
        return is_string($entry)
            && preg_match('/^(?:(?:\*\.)?[a-z0-9_-]+(?:\.[a-z0-9_-]+)*|\[[0-9a-f:.]+\])$/iD', $entry) === 1;
    }

    /**
     * @param string $host a Host header value, with or without a port. One that is not a host name or address is
     *     never allowed: `evil.test#.example.com` ends like a subdomain, but a link to it leads to evil.test
     *
     * @psalm-mutation-free
     */
    public function allows(string $host): bool
    {
        if ($host !== '' && preg_match('/^(?:[a-z0-9._-]+|\[[0-9a-f:.]+\])(?::\d+)?$/iD', $host) !== 1) {
            return false;
        }
        if ($this->hosts === []) {
            return true;
        }
        $host = strtolower(preg_replace('/:\d+$/D', '', $host) ?? '');
        foreach ($this->hosts as $entry) {
            $entry = strtolower($entry);
            if ($host === $entry || (str_starts_with($entry, '*.') && str_ends_with($host, substr($entry, 1)))) {
                return true;
            }
        }

        return false;
    }
}
