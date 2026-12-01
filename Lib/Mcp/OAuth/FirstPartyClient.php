<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use InvalidArgumentException;

/**
 * The project's own app, named in its config rather than registered: a desktop app that signs in to its web backend
 * through the system browser (RFC 8252). It is a public client (PKCE, no secret) whose redirect URIs are on the
 * loopback address only (127.0.0.1 or [::1], any port at sign-in; never `localhost`, RFC 8252 section 8.3). The
 * consent page sees it as AuthorizationRequest::$firstParty, for a one-click confirmation.
 *
 * It may be limited to some resources and scopes (the first of each is what a request without them gets) and have
 * its own token lifetimes. With $device it may also sign in with the device flow (RFC 8628, DeviceAuthorization:
 * OAuthConfig::$devicePath must be set), and then needs no redirect URI.
 */
final readonly class FirstPartyClient
{
    private const string LOOPBACK = '~^http://(127\.0\.0\.1|\[::1\])(/[^\s?#]*)?$~';

    /**
     * @param string $clientId lowercase letters, digits and `.-_`, 3 to 64 characters, such as `desktop`; not 32 hex
     *     digits (a registered app's) nor a URL (a metadata document's)
     * @param list<string> $redirectUris `http://127.0.0.1/<path>` or `http://[::1]/<path>`, without a port: the app
     *     picks one each time
     * @param list<string> $resources resource names (OAuthConfig::resources()); none means all
     * @param list<string> $scopes the server's scopes it may get; none means all
     * @param ?int $accessTtl seconds, instead of OAuthConfig::$accessTtl
     * @param ?int $refreshTtl seconds, instead of OAuthConfig::$refreshTtl
     * @param bool $device whether it may use the device flow
     * @throws InvalidArgumentException
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public string $clientId,
        public string $name,
        public array $redirectUris,
        public array $resources = [],
        public array $scopes = [],
        public ?int $accessTtl = null,
        public ?int $refreshTtl = null,
        public bool $device = false,
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9._-]{2,63}$/D', $clientId) !== 1 || preg_match('/^[0-9a-f]{32}$/', $clientId) === 1) {
            throw new InvalidArgumentException('First-party client id ' . $clientId . ': use 3 to 64 lowercase letters,'
                . ' digits and .-_ (not 32 hex digits)');
        }
        if (trim($name) === '' || ($redirectUris === [] && ! $device)) {
            throw new InvalidArgumentException('First-party client ' . $clientId . ' needs a name and a redirect URI'
                . ' (or the device flow)');
        }
        foreach ($redirectUris as $uri) {
            if (preg_match(self::LOOPBACK, $uri) !== 1) {
                throw new InvalidArgumentException('First-party client ' . $clientId . ': ' . $uri . ' is not'
                    . ' http://127.0.0.1/<path> or http://[::1]/<path> (no port, no localhost)');
            }
        }
        if (($accessTtl ?? 1) < 1 || ($refreshTtl ?? 1) < 1) {
            throw new InvalidArgumentException('First-party client ' . $clientId . ': token lifetimes are seconds > 0');
        }
    }

    /**
     * Its row in $store (grants refer to it), written when the config's name or redirect URIs are new to it. It is
     * kept like a metadata document's: a public client that the cleanup of unapproved registrations leaves alone.
     *
     * @psalm-impure
     */
    public function stored(Store $store): Client
    {
        $row = $store->client($this->clientId);
        if ($row !== null && $row->name === $this->name && $row->redirectUris === $this->redirectUris) {
            return $row;
        }

        return $store->saveDocumentClient($this->clientId, $this->name, $this->redirectUris);
    }

    /**
     * The resources it may get tokens for, out of the server's (name => URL), in its own order.
     *
     * @param array<string, string> $all OAuthConfig::resources()
     * @return array<string, string>
     *
     * @psalm-mutation-free
     */
    public function resourcesOf(array $all): array
    {
        if ($this->resources === []) {
            return $all;
        }
        $offered = [];
        foreach ($this->resources as $name) {
            if (isset($all[$name])) {
                $offered[$name] = $all[$name];
            }
        }

        return $offered;
    }

    /**
     * The scopes it may get, out of the server's.
     *
     * @param list<string> $all OAuthConfig::$scopes
     * @return list<string>
     *
     * @psalm-mutation-free
     */
    public function scopesOf(array $all): array
    {
        return $this->scopes === [] ? $all : array_values(array_intersect($this->scopes, $all));
    }
}
