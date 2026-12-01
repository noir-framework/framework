<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use InvalidArgumentException;
use JsonException;

/**
 * What a request for tokens gets (the resources and scope of an authorization code or device code request) and what
 * the approval page may change: a narrower scope, and data for the connection. Shared by the code flow
 * (Authorization) and the device flow (DeviceAuthorization, DeviceApproval).
 */
final readonly class Consent
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(private OAuthConfig $config)
    {
    }

    /**
     * The resources a request of app $clientId gets (space-separated URLs): those it names in $sent (as for
     * Authorization::resources()), else the first the app may have.
     *
     * @throws OAuthError invalid_target when it names one the server (or this first-party app) does not have
     *
     * @psalm-mutation-free
     */
    public function resource(string $clientId, mixed $sent): string
    {
        $firstParty = $this->config->clients[$clientId] ?? null;
        $offered = $firstParty?->resourcesOf($this->config->resources()) ?? $this->config->resources();
        $resources = Authorization::resources($sent);
        if (array_diff($resources, $offered) !== []) {
            throw new OAuthError('invalid_target', 'This server only issues tokens for ' . implode(', ', $offered)
                . ($firstParty === null ? '' : ' to this app'));
        }

        return $resources === [] ? array_values($offered)[0] ?? $this->config->defaultResource()
            : implode(' ', $resources);
    }

    /**
     * The scope a request of app $clientId for $sent (space-separated) gets: the scopes it asks that the server (or
     * this first-party app) has, else all of those. Others are left out (RFC 6749 section 3.3: it may grant less than
     * asked).
     *
     * @psalm-mutation-free
     */
    public function scope(string $clientId, string $sent): string
    {
        $firstParty = $this->config->clients[$clientId] ?? null;
        $scopes = $firstParty?->scopesOf($this->config->scopes) ?? $this->config->scopes;
        $known = array_values(array_intersect(explode(' ', $sent), $scopes));

        return implode(' ', $known === [] ? $scopes : array_unique($known));
    }

    /**
     * The scope an approval grants: $requested, or $chosen (the approval page's narrower choice, such as "read only")
     * when it only narrows it (OAuthConfig::narrows()).
     *
     * @throws OAuthError invalid_scope when $chosen is not within $requested
     *
     * @psalm-mutation-free
     */
    public function narrowed(string $requested, ?string $chosen): string
    {
        if ($chosen === null) {
            return $requested;
        }
        $granted = implode(' ', array_values(array_unique(array_filter(explode(' ', trim($chosen))))));
        if (! $this->config->narrows($requested, $granted)) {
            throw new OAuthError('invalid_scope', 'The approved scope (' . $granted . ') is not within the'
                . ' requested one (' . $requested . ')');
        }

        return $granted;
    }

    /**
     * That the approval page's $data is JSON-serialisable and at most Authorization::MAX_DATA bytes as JSON.
     *
     * @param array<array-key, mixed> $data
     * @throws InvalidArgumentException
     *
     * @psalm-pure
     */
    public static function checkData(array $data): void
    {
        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('The connection data is not JSON-serialisable', 0, $e);
        }
        if (strlen($json) > Authorization::MAX_DATA) {
            throw new InvalidArgumentException('The connection data is over ' . Authorization::MAX_DATA
                . ' bytes as JSON');
        }
    }
}
