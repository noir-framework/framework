<?php

declare(strict_types=1);

namespace Noirapi\Auth\Providers;

use Curl\Curl;
use Noirapi\Auth\Contracts\AuthProviderInterface;
use Noirapi\Auth\OAuthResult;
use Noirapi\Helpers\Utils;
use Noirapi\Lib\Session;
use Random\RandomException;
use RuntimeException;
use SensitiveParameter;

/**
 * Abstract base for OAuth 2.0 authorization-code providers.
 *
 * Subclasses must implement:
 *   getAuthorizationUrl() — provider's /authorize endpoint
 *   getTokenUrl() — provider's /token endpoint
 *   getScopes() — list of requested scopes
 *   fetchUser() — fetch profile using the access token
 *
 * @psalm-api
 */
abstract class OAuthProvider implements AuthProviderInterface
{
    private const string SESSION_STATE_KEY = 'oauth_state';
    private const string SESSION_ACTION_KEY = 'oauth_action';
    private const string SESSION_VERIFIER_KEY = 'oauth_verifier';

    /** the PKCE verifier of the sign-in being finished (null: none was sent) */
    private ?string $verifier = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        protected readonly string $clientId,
        #[SensitiveParameter]
        protected readonly string $clientSecret,
        protected readonly string $redirectUri,
    ) {
    }

    /* ── Abstract interface ──────────────────────────────────── */

    /** @psalm-pure */
    abstract protected function getAuthorizationUrl(): string;

    /** @psalm-pure */
    abstract protected function getTokenUrl(): string;

    /**
     * @return string[]
     *
     * @psalm-pure
     */
    abstract protected function getScopes(): array;

    /**
     * Exchange an access token for a normalised OAuthResult.
     *
     * @psalm-impure
     */
    abstract public function fetchUser(#[SensitiveParameter] string $accessToken): OAuthResult;

    /* ── Public API ──────────────────────────────────────────── */

    /**
     * Build the redirect URL to send the browser to the provider.
     *
     * @param string $action  'login' (default) or 'connect' (linking to existing account)
     * @throws RandomException
     */
    public function getRedirectUrl(string $action = 'login'): string
    {
        $state = bin2hex(random_bytes(16));
        Session::set(self::SESSION_STATE_KEY, null, $state);
        Session::set(self::SESSION_ACTION_KEY, null, $action);
        $pkce = [];
        if ($this->usesPkce()) {
            $verifier = bin2hex(random_bytes(32));
            Session::set(self::SESSION_VERIFIER_KEY, null, $verifier);
            $pkce = [
                'code_challenge'        => Utils::base64UrlEncode(hash('sha256', $verifier, true)),
                'code_challenge_method' => 'S256',
            ];
        }

        return $this->getAuthorizationUrl() . '?' . http_build_query(
            array_merge(
                [
                    'client_id'     => $this->clientId,
                    'redirect_uri'  => $this->redirectUri,
                    'response_type' => 'code',
                    'scope'         => implode(' ', $this->getScopes()),
                    'state'         => $state,
                ],
                $pkce,
                $this->extraAuthParams()
            )
        );
    }

    /**
     * Validate the callback, exchange the code, and return an OAuthResult.
     *
     * @param array<string,mixed> $queryParams  Contents of $_GET from the callback URL
     * @return array{result: OAuthResult, action: string}
     * @throws RuntimeException  on state mismatch, provider error, or token failure
     */
    public function handleCallback(array $queryParams): array
    {
        $expected = Session::get(self::SESSION_STATE_KEY);
        $action = Session::get(self::SESSION_ACTION_KEY) ?? 'login';
        $verifier = Session::get(self::SESSION_VERIFIER_KEY);
        $this->verifier = is_string($verifier) ? $verifier : null;
        Session::remove(self::SESSION_STATE_KEY);
        Session::remove(self::SESSION_ACTION_KEY);
        Session::remove(self::SESSION_VERIFIER_KEY);

        $code = self::codeFrom($queryParams, $expected);
        $tokenData = $this->exchangeCode($code);
        $accessToken = $tokenData['access_token'] ?? '';

        if ($accessToken === '') {
            throw new RuntimeException('No access token in provider response.');
        }

        $result = $this->fetchUser($accessToken)->withTokens(
            $accessToken,
            $tokenData['refresh_token'] ?? null,
            isset($tokenData['expires_in']) ? time() + (int) $tokenData['expires_in'] : null,
        );

        return ['result' => $result, 'action' => $action];
    }

    /**
     * The code in the provider's answer.
     *
     * @param array<string,mixed> $queryParams
     * @param mixed $expected the state this session's sign-in was started with
     * @throws RuntimeException  on state mismatch, provider error, or a missing code
     *
     * @psalm-pure
     */
    private static function codeFrom(array $queryParams, mixed $expected): string
    {
        /* CSRF state check */
        $state = $queryParams['state'] ?? '';
        if (! is_string($expected) || $expected === '' || ! is_string($state) || ! hash_equals($expected, $state)) {
            throw new RuntimeException('Invalid OAuth state — possible CSRF attempt.');
        }

        /* Provider-side error */
        if (isset($queryParams['error'])) {
            $desc = $queryParams['error_description'] ?? $queryParams['error'];

            throw new RuntimeException('Provider error: ' . (is_string($desc) ? $desc : 'unknown'));
        }

        $code = $queryParams['code'] ?? '';
        if (! is_string($code) || $code === '') {
            throw new RuntimeException('No authorisation code received.');
        }

        return $code;
    }

    /**
     * Exchange a refresh token for a new access token and updated OAuthResult.
     *
     * @throws RuntimeException  if the provider returns an error or no access token
     */
    public function refreshAccessToken(#[SensitiveParameter] string $refreshToken): OAuthResult
    {
        $curl = new Curl();
        $curl->setHeader('Accept', 'application/json');
        $curl->post($this->getTokenUrl(), [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $refreshToken,
            'grant_type'    => 'refresh_token',
        ]);

        if ($curl->error) {
            throw new RuntimeException('Token refresh failed: ' . $curl->errorMessage);
        }

        /** @noinspection JsonEncodingApiUsageInspection */
        $data = is_string($curl->response)
            ? json_decode($curl->response, true)
            : (array) $curl->response;

        if (isset($data['error'])) {
            throw new RuntimeException('Token refresh error: ' . ($data['error_description'] ?? $data['error']));
        }

        $accessToken = $data['access_token'] ?? '';
        if ($accessToken === '') {
            throw new RuntimeException('No access token in refresh response.');
        }

        return $this->fetchUser($accessToken)->withTokens(
            $accessToken,
            $data['refresh_token'] ?? $refreshToken,
            isset($data['expires_in']) ? time() + (int) $data['expires_in'] : null,
        );
    }

    /* ── Protected helpers ───────────────────────────────────── */

    /**
     * Whether to send a PKCE challenge (RFC 7636, S256): the provider then gives tokens for the code only to whoever
     * started the sign-in, so a stolen code is worth nothing. Off here, as not every provider knows it; a subclass
     * whose provider does should answer true. An own exchangeCode() then has to send $this->pkceFields() too.
     *
     * @psalm-suppress MissingPureAnnotation
     *
     * @psalm-pure
     */
    protected function usesPkce(): bool
    {
        return false;
    }

    /**
     * What the token request adds for PKCE.
     *
     * @return array<string, string>
     * @psalm-mutation-free
     */
    protected function pkceFields(): array
    {
        return $this->verifier === null ? [] : ['code_verifier' => $this->verifier];
    }

    /**
     * Extra query params appended to the authorization URL.
     * Override in subclasses e.g. ['access_type' => 'offline'] for Google.
     *
     * @return array<string,string>
     *
     * @psalm-suppress MissingPureAnnotation
     *
     * @psalm-pure
     */
    protected function extraAuthParams(): array
    {
        return [];
    }

    /**
     * POST the authorization code to the token endpoint and return the decoded response.
     *
     * @return array<string,mixed>
     * @throws RuntimeException
     */
    protected function exchangeCode(#[SensitiveParameter] string $code): array
    {
        $curl = new Curl();
        $curl->setHeader('Accept', 'application/json');
        $curl->post($this->getTokenUrl(), [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code'          => $code,
            'redirect_uri'  => $this->redirectUri,
            'grant_type'    => 'authorization_code',
        ] + $this->pkceFields());

        if ($curl->error) {
            throw new RuntimeException('Token exchange failed: ' . $curl->errorMessage);
        }

        /** @noinspection JsonEncodingApiUsageInspection */
        $data = is_string($curl->response)
            ? json_decode($curl->response, true)
            : (array) $curl->response;

        if (isset($data['error'])) {
            throw new RuntimeException('Token error: ' . ($data['error_description'] ?? $data['error']));
        }

        return $data ?? [];
    }

    /** Convenience: GET a JSON endpoint with a Bearer token. */
    protected function bearerGet(string $url, string $accessToken, array $extraHeaders = []): array
    {
        $curl = new Curl();
        $curl->setHeader('Authorization', 'Bearer ' . $accessToken);
        $curl->setHeader('Accept', 'application/json');

        foreach ($extraHeaders as $name => $value) {
            $curl->setHeader($name, $value);
        }

        $curl->get($url);

        if ($curl->error) {
            throw new RuntimeException("API call to $url failed: " . $curl->errorMessage);
        }

        /** @noinspection JsonEncodingApiUsageInspection */
        return is_string($curl->response)
            ? (json_decode($curl->response, true) ?? [])
            : (array) $curl->response;
    }
}
