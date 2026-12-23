<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use Closure;
use Random\RandomException;
use SensitiveParameter;

/**
 * The token endpoint (an approved code with its PKCE verifier, an approved device code (RFC 8628,
 * DeviceAuthorization), or a refresh token, for a new token pair; refresh tokens rotate on use), revocation
 * (RFC 7009) and the check of a request's bearer token, which must be for the resource asked about (RFC 8707
 * audience; the MCP endpoint by default). No tokens are issued or refreshed for an account the project no longer
 * allows.
 */
final readonly class Tokens
{
    /** @var Closure(string): bool whether the account may still use the server */
    private Closure $allowed;

    /**
     * @param (Closure(string): bool)|null $allowed whether account $subject may still use the server (all by default)
     *
     * @psalm-mutation-free
     */
    public function __construct(private OAuthConfig $config, private Store $store, ?Closure $allowed = null)
    {
        $this->allowed = $allowed ?? static fn (string $subject): bool => $subject !== '';
    }

    /**
     * The token endpoint for the form fields $post (`resource` may be a list: Authorization::query()).
     *
     * @param array<array-key, mixed> $post
     * @param ?string $authorization the Authorization header (HTTP Basic client authentication)
     * @return array<string, mixed>
     * @throws OAuthError
     * @throws RandomException
     */
    public function token(array $post, #[SensitiveParameter] ?string $authorization): array
    {
        $field = static fn (string $key): string => is_string($post[$key] ?? null) ? $post[$key] : '';
        $client = $this->authenticateClient($field('client_id'), $field('client_secret'), $authorization);
        $resources = Authorization::resources($post['resource'] ?? null);

        return match ($field('grant_type')) {
            'authorization_code'            => $this->exchange($client, $field, $resources),
            'refresh_token'                 => $this->refresh($client, $field('refresh_token')),
            DeviceAuthorization::GRANT_TYPE => $this->device($client, $field('device_code'), $resources),
            default                         => throw new OAuthError('unsupported_grant_type', 'grant_type must be'
                . ' authorization_code, refresh_token or ' . DeviceAuthorization::GRANT_TYPE),
        };
    }

    /**
     * RFC 7009: the app ends its connection. An unknown token is no error.
     *
     * @param array<array-key, mixed> $post
     * @throws OAuthError
     */
    public function revoke(array $post, #[SensitiveParameter] ?string $authorization): void
    {
        $field = static fn (string $key): string => is_string($post[$key] ?? null) ? $post[$key] : '';
        $client = $this->authenticateClient($field('client_id'), $field('client_secret'), $authorization);
        if ($field('token') === '') {
            throw new OAuthError('invalid_request', 'token is required');
        }
        $this->store->revoke(hash('sha256', $field('token')), $client->id);
        $this->store->revoke(RefreshToken::hash($field('token')), $client->id);
    }

    /**
     * The connection behind an "Authorization: Bearer" header, or null (none, unknown, expired, or not for resource
     * URL $resource, which is the MCP endpoint's when null). The project still decides whether the account may use
     * the server.
     */
    public function authenticate(#[SensitiveParameter] ?string $authorization, ?string $resource = null): ?Grant
    {
        $token = self::bearer($authorization);
        $grant = $token === null ? null : $this->store->grantByAccess(hash('sha256', $token));
        if ($grant === null || ! $grant->isFor($resource ?? $this->config->resource())) {
            return null;
        }
        $this->store->touch($grant);

        return $grant;
    }

    /**
     * The token of an "Authorization: Bearer <token>" header, or null.
     *
     * @psalm-pure
     */
    public static function bearer(#[SensitiveParameter] ?string $authorization): ?string
    {
        if ($authorization === null || ! str_starts_with(strtolower($authorization), 'bearer ')) {
            return null;
        }
        $token = trim(substr($authorization, 7));

        return preg_match('/^[0-9a-f]{64}$/', $token) === 1 ? $token : null;
    }

    /**
     * @param callable(string): string $field
     * @param list<string> $resources the resources the request names: each must be one the code is for
     * @return array<string, mixed>
     * @throws OAuthError
     * @throws RandomException
     */
    private function exchange(Client $client, callable $field, array $resources): array
    {
        $sent = $field('code');
        $code = preg_match('/^[0-9a-f]{64}$/', $sent) === 1 ? $this->store->takeCode(hash('sha256', $sent)) : null;
        // OAuth 2.1 still sends redirect_uri when the request had it; when sent, it must be the same.
        $sameRedirect = $code !== null && in_array($field('redirect_uri'), ['', $code['redirect_uri']], true);
        if ($code === null) {
            $this->endReusedCode($client, $sent, $field('code_verifier'));
        }
        if ($code === null || $code['client'] !== $client->id || ! $sameRedirect) {
            throw new OAuthError('invalid_grant', 'The code is unknown, expired, already used or not for this app');
        }
        if (! self::pkceMatches($field('code_verifier'), $code['challenge'])) {
            throw new OAuthError('invalid_grant', 'The code verifier does not match the code challenge');
        }

        $data = $code['data'] ?? [];
        $refresh = RefreshToken::first($sent, $field('code_verifier'));

        return $this->issue($client, $code['subject'], $code['scope'], $code['resource'], $data, $resources, $refresh);
    }

    /**
     * A code that comes a second time with its verifier: two parties have both, so the connection made from it ends
     * (OAuth 2.1 section 4.1.3). Without the right verifier nothing happens, so knowing a used code is not enough to
     * end someone's connection. No grace: an app sends its code once.
     *
     * @throws RandomException
     */
    private function endReusedCode(Client $client, #[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): void
    {
        [, $refreshTtl] = $this->lifetimes($client);
        // one second more: a connection made just now expires exactly $refreshTtl from now
        RefreshToken::endReused($this->store, RefreshToken::first($code, $verifier), $client->id, $refreshTtl, -1);
    }

    /**
     * RFC 8628 section 3.4: an app polling with its device code.
     *
     * @param list<string> $resources the resources the request names: each must be one the device code is for
     * @return array<string, mixed>
     * @throws OAuthError
     * @throws RandomException
     */
    private function device(Client $client, #[SensitiveParameter] string $deviceCode, array $resources): array
    {
        if (! $this->store instanceof HasDeviceStore) {
            throw new OAuthError('unsupported_grant_type', 'This server does not offer the device flow');
        }
        $code = new DeviceAuthorization($this->config, $this->store)->redeem($client, $deviceCode);

        return $this->issue($client, $code->subject, $code->scope, $code->resource, $code->data, $resources, RefreshToken::next());
    }

    /**
     * A new connection of account $subject to app $client, from an approved code or device code: the first token
     * pair, when $resources (what the token request names) are all ones the approval was for (space-separated
     * $resource) and the project still allows the account.
     *
     * @param array<array-key, mixed> $data
     * @param list<string> $resources
     * @param string $refresh the connection's first refresh token
     * @return array<string, mixed>
     * @throws OAuthError
     * @throws RandomException
     */
    private function issue(
        Client $client,
        string $subject,
        string $scope,
        string $resource,
        array $data,
        array $resources,
        #[SensitiveParameter]
        string $refresh,
    ): array {
        $granted = explode(' ', $resource);
        if (array_diff($resources, $granted) !== []) {
            throw new OAuthError('invalid_target', 'The code was issued for ' . implode(', ', $granted));
        }
        if (! ($this->allowed)($subject)) {
            throw new OAuthError('invalid_grant', 'The account is no longer active');
        }
        $access = bin2hex(random_bytes(32));
        [$accessTtl, $refreshTtl] = $this->lifetimes($client);
        $this->store->createGrant(
            $client->id,
            $subject,
            $scope,
            $resource,
            hash('sha256', $access),
            RefreshToken::hash($refresh),
            $accessTtl,
            $refreshTtl,
            $data,
        );

        return self::tokens($access, $refresh, $scope, $accessTtl);
    }

    /**
     * The next token pair. A refresh token that was already replaced means that two parties hold the connection's
     * tokens, the app and someone who copied one, so the connection ends for both (OAuth 2.1 section 4.3.1).
     *
     * @return array<string, mixed>
     * @throws OAuthError
     * @throws RandomException
     */
    private function refresh(Client $client, #[SensitiveParameter] string $sent): array
    {
        [$accessTtl, $refreshTtl] = $this->lifetimes($client);
        [$grant, $hash] = RefreshToken::find($this->store, $sent);
        if ($grant === null) {
            RefreshToken::endReused($this->store, $sent, $client->id, $refreshTtl);
        }
        if ($grant === null || $grant->clientId !== $client->id || ! ($this->allowed)($grant->subject)) {
            throw new OAuthError('invalid_grant', 'The refresh token is unknown, expired or revoked');
        }
        $access = bin2hex(random_bytes(32));
        $refresh = RefreshToken::next($sent);
        $rotated = $this->store->rotate(
            $grant->id,
            $hash,
            hash('sha256', $access),
            RefreshToken::hash($refresh),
            $accessTtl,
            $refreshTtl,
        );
        if (! $rotated) {
            throw new OAuthError('invalid_grant', 'The refresh token was already used');
        }

        return self::tokens($access, $refresh, $grant->scope, $accessTtl);
    }

    /**
     * The access and refresh token lifetimes for $client: a first-party client's own, else the config's.
     *
     * @return array{int, int}
     *
     * @psalm-mutation-free
     */
    private function lifetimes(Client $client): array
    {
        $firstParty = $this->config->clients[$client->clientId] ?? null;

        return [
            $firstParty->accessTtl ?? $this->config->accessTtl,
            $firstParty->refreshTtl ?? $this->config->refreshTtl,
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @psalm-pure
     */
    private static function tokens(
        #[SensitiveParameter]
        string $access,
        #[SensitiveParameter]
        string $refresh,
        string $scope,
        int $expiresIn,
    ): array {
        return [
            'access_token'  => $access,
            'token_type'    => 'Bearer',
            'expires_in'    => $expiresIn,
            'refresh_token' => $refresh,
            'scope'         => $scope,
        ];
    }

    /**
     * The app making a token or revocation request: client_id (+ client_secret) from the body or HTTP Basic.
     *
     * @throws OAuthError
     */
    private function authenticateClient(
        string $clientId,
        #[SensitiveParameter]
        string $secret,
        #[SensitiveParameter]
        ?string $authorization,
    ): Client {
        if ($authorization !== null && str_starts_with(strtolower($authorization), 'basic ')) {
            $decoded = base64_decode(substr($authorization, 6), true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                [$user, $password] = explode(':', $decoded, 2);
                $clientId = urldecode($user);
                $secret = urldecode($password);
            }
        }
        $client = $this->knownClient($clientId);
        if ($client === null || ! $client->secretMatches($secret === '' ? null : $secret)) {
            throw new OAuthError('invalid_client', 'Unknown app or wrong client secret', 401);
        }

        return $client;
    }

    /**
     * The stored app with this client_id: a registered app's, a metadata document's, or a first-party client's while
     * the config still names it.
     */
    private function knownClient(string $clientId): ?Client
    {
        $known = isset($this->config->clients[$clientId]) || preg_match('/^[0-9a-f]{32}$/', $clientId) === 1
            || ClientDocuments::isDocumentUrl($clientId);

        return $known ? $this->store->client($clientId) : null;
    }

    /**
     * Whether the PKCE verifier hashes (S256) to the challenge.
     *
     * @psalm-pure
     */
    private static function pkceMatches(#[SensitiveParameter] string $verifier, string $challenge): bool
    {
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1) {
            return false;
        }
        $hashed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $hashed);
    }
}
