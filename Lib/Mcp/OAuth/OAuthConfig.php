<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use InvalidArgumentException;
use Noirapi\Config;
use Noirapi\Lib\Request;

/**
 * The OAuth 2.1 authorization server of a project, in front of its MCP endpoint and/or its own API: who issues the
 * tokens (the issuer, the project's public URL), the protected resources tokens can be for (RFC 8707 audiences: the
 * MCP endpoint's URL unless mcpPath is '', plus $resources), the consent page the project renders
 * (authorizationPath), the scopes, the token lifetimes and the browser origins allowed to call the MCP endpoint
 * besides the issuer's own.
 */
final readonly class OAuthConfig
{
    /** The name of the MCP endpoint among resources(). */
    public const string MCP = 'mcp';

    /** @var array<string, FirstPartyClient> the project's own apps, by client_id */
    public array $clients;

    /**
     * @param non-empty-list<string> $scopes the first is what a request without a scope gets
     * @param list<string> $allowedOrigins extra Origin values allowed on the MCP endpoint
     * @param array<string, list<string>> $impliedScopes scope => the narrower scopes it includes (e.g.
     *     ['statements' => ['statements:read']]), for a consent page that grants less than was asked
     * @param array<string, string> $resources name => path on the issuer (e.g. ['api' => '/api']): more resources a
     *     token can be for besides the MCP endpoint; the name `mcp` is the MCP endpoint's own
     * @param list<FirstPartyClient> $clients the project's own apps (a desktop app signing in to its backend)
     * @throws InvalidArgumentException when a resource is not a path or is named `mcp`, or a client names a resource or
     *     scope this server does not have, or shares its client_id with another
     *
     * @SuppressWarnings("PHPMD.ExcessiveParameterList") public API: settings are added at the end, as named
     *     arguments with defaults, so existing projects keep working
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public string $issuer,
        public array $scopes,
        public string $resourceName,
        public string $authorizationPath,
        public string $mcpPath = '/mcp',
        public string $documentationPath = '',
        public int $accessTtl = 3600,
        public int $refreshTtl = 30 * 86_400,
        public int $codeTtl = 300,
        public array $allowedOrigins = [],
        public array $impliedScopes = [],
        public array $resources = [],
        array $clients = [],
    ) {
        foreach ($resources as $name => $path) {
            if ($name === self::MCP || preg_match('~^/[^\s?#]*$~', $path) !== 1 || rtrim($path, '/') === '') {
                throw new InvalidArgumentException('Resource ' . $name . ' must be a path such as /api, not named '
                    . self::MCP);
            }
        }
        $this->clients = $this->checked($clients);
    }

    /**
     * @param list<FirstPartyClient> $clients
     * @return array<string, FirstPartyClient>
     * @throws InvalidArgumentException
     *
     * @psalm-mutation-free
     */
    private function checked(array $clients): array
    {
        $byId = [];
        foreach ($clients as $client) {
            $resources = array_diff($client->resources, array_keys($this->resources()));
            $scopes = array_diff($client->scopes, $this->scopes);
            if (isset($byId[$client->clientId]) || $resources !== [] || $scopes !== []) {
                throw new InvalidArgumentException('First-party client ' . $client->clientId . ': a second one with'
                    . ' this id, or resources or scopes this server does not have ('
                    . implode(' ', [...$resources, ...$scopes]) . ')');
            }
            $byId[$client->clientId] = $client;
        }

        return $byId;
    }

    /**
     * Whether granting $chosen (space-separated) instead of $requested only narrows it: every chosen scope is one of
     * this server's, and requested or included in a requested one (impliedScopes, followed through).
     *
     * @psalm-mutation-free
     */
    public function narrows(string $requested, string $chosen): bool
    {
        $within = array_values(array_filter(explode(' ', $requested)));
        $queue = $within;
        while ($queue !== []) {
            foreach ($this->impliedScopes[array_pop($queue)] ?? [] as $implied) {
                if (! in_array($implied, $within, true)) {
                    $within[] = $implied;
                    $queue[] = $implied;
                }
            }
        }
        $picked = array_values(array_filter(explode(' ', $chosen)));

        return $picked !== []
            && array_diff($picked, $this->scopes) === []
            && array_diff($picked, $within) === [];
    }

    /**
     * The issuer for $request: the config's `public_url`, else the request's own scheme and host.
     */
    public static function issuerFor(Request $request): string
    {
        /** @var mixed $url a config value */
        $url = Config::get('public_url');

        return is_string($url) && $url !== '' ? rtrim($url, '/') : rtrim($request->baseUrl(), '/');
    }

    /**
     * The MCP endpoint's URL (the `mcp` resource).
     *
     * @psalm-mutation-free
     */
    public function resource(): string
    {
        return $this->issuer . $this->mcpPath;
    }

    /**
     * The resources tokens can be for, name => URL: the MCP endpoint first (unless mcpPath is ''), then $resources.
     *
     * @return array<string, string>
     *
     * @psalm-mutation-free
     */
    public function resources(): array
    {
        $urls = $this->mcpPath === '' ? [] : [self::MCP => $this->resource()];
        foreach ($this->resources as $name => $path) {
            $urls[$name] = $this->issuer . rtrim($path, '/');
        }

        return $urls;
    }

    /**
     * The URL of resource $name (the default resource when null).
     *
     * @throws InvalidArgumentException when there is no such resource
     *
     * @psalm-mutation-free
     */
    private function namedUrl(?string $name): string
    {
        return $name === null ? $this->defaultResource()
            : $this->resources()[$name] ?? throw new InvalidArgumentException('No resource named ' . $name);
    }

    /**
     * What a request that names no resource gets: the first of resources().
     *
     * @psalm-mutation-free
     */
    public function defaultResource(): string
    {
        return array_values($this->resources())[0] ?? throw new InvalidArgumentException('No resources: set mcpPath'
            . ' or $resources');
    }

    /**
     * The name of the resource whose path on the issuer is $path ('' for the default resource), or null.
     *
     * @psalm-mutation-free
     */
    public function resourceAt(string $path): ?string
    {
        $url = $path === '' || $path === '/' ? $this->defaultResource() : $this->issuer . '/' . trim($path, '/');
        $name = array_search($url, $this->resources(), true);

        return is_string($name) ? $name : null;
    }

    /**
     * Where resource $name's RFC 9728 metadata is (the default resource's when null: the MCP endpoint's, if any).
     *
     * @psalm-mutation-free
     */
    public function resourceMetadataUrl(?string $name = null): string
    {
        return $this->issuer . '/.well-known/oauth-protected-resource'
            . substr($this->namedUrl($name), strlen($this->issuer));
    }

    /**
     * The default scope, space-separated as OAuth writes scopes.
     *
     * @psalm-mutation-free
     */
    public function scope(): string
    {
        return implode(' ', $this->scopes);
    }

    /**
     * RFC 8414 authorization server metadata.
     *
     * @return array<string, mixed>
     *
     * @psalm-mutation-free
     */
    public function serverMetadata(): array
    {
        $methods = ['none', 'client_secret_post', 'client_secret_basic'];
        $metadata = [
            'issuer'                                         => $this->issuer,
            'authorization_endpoint'                         => $this->issuer . $this->authorizationPath,
            'token_endpoint'                                 => $this->issuer . '/oauth/token',
            'registration_endpoint'                          => $this->issuer . '/oauth/register',
            'revocation_endpoint'                            => $this->issuer . '/oauth/revoke',
            'response_types_supported'                       => ['code'],
            'response_modes_supported'                       => ['query'],
            'grant_types_supported'                          => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported'               => ['S256'],
            'token_endpoint_auth_methods_supported'          => $methods,
            'revocation_endpoint_auth_methods_supported'     => $methods,
            'scopes_supported'                               => $this->scopes,
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported'          => true,
        ];
        if ($this->documentationPath !== '') {
            $metadata['service_documentation'] = $this->issuer . $this->documentationPath;
        }

        return $metadata;
    }

    /**
     * RFC 9728 protected resource metadata of resource $name (the default resource when null).
     *
     * @return array<string, mixed>
     *
     * @psalm-mutation-free
     */
    public function resourceMetadata(?string $name = null): array
    {
        $metadata = [
            'resource'                 => $this->namedUrl($name),
            'authorization_servers'    => [$this->issuer],
            'scopes_supported'         => $this->scopes,
            'bearer_methods_supported' => ['header'],
            'resource_name'            => $this->resourceName,
        ];
        if ($this->documentationPath !== '') {
            $metadata['resource_documentation'] = $this->issuer . $this->documentationPath;
        }

        return $metadata;
    }
}
