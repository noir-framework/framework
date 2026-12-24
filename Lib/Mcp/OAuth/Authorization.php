<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use InvalidArgumentException;
use Noirapi\Lib\Request;
use Noirapi\Lib\Security\Csrf;
use Random\RandomException;

/**
 * The authorization endpoint behind a project's consent page. The project's controller (behind its own sign-in)
 * calls client() first: until the app and its redirect URI are known, errors are shown on the page, never sent to
 * the redirect URI. Then request() checks the rest (an error now goes back to the app with refusal()), the page
 * shows the request, and approve() or refusal() answer the address to send the browser back to.
 */
final readonly class Authorization
{
    /** Bytes the consent page's data may take as JSON: a few choices, not a document. */
    public const int MAX_DATA = 4096;

    /**
     * @param ?Request $http the browser's request (OAuthServer::authorization() gives it): approve() then only
     *     answers a POST from a page of this site
     *
     * @psalm-mutation-free
     */
    public function __construct(
        private OAuthConfig $config,
        private Store $store,
        private ClientDocuments $documents,
        private ?Request $http = null,
    ) {
    }

    /**
     * The app asking, when $redirectUri is one it registered (or its metadata document lists, or the config gives a
     * first-party client).
     *
     * @throws OAuthError
     */
    public function client(mixed $clientId, mixed $redirectUri): Client
    {
        $client = null;
        $firstParty = is_string($clientId) ? $this->config->clients[$clientId] ?? null : null;
        if ($firstParty !== null) {
            $client = $firstParty->stored($this->store);
        } elseif (is_string($clientId) && preg_match('/^[0-9a-f]{32}$/', $clientId) === 1) {
            $client = $this->store->client($clientId);
        } elseif (is_string($clientId) && ClientDocuments::isDocumentUrl($clientId)) {
            $client = $this->documents->client($clientId);
        }
        if ($client === null) {
            throw new OAuthError('invalid_client', 'This app is not registered here (any more). Remove the connector'
                . ' in the app and add it again.');
        }
        if (! is_string($redirectUri) || ! $client->allowsRedirect($redirectUri)) {
            throw new OAuthError('invalid_request', 'The app sent a return address it did not register.');
        }

        return $client;
    }

    /**
     * The rest of the request (query or form fields) for $client, checked. `resource` may name several resources
     * (RFC 8707): as a list, space-separated, or repeated in the query string (use query() for that, since PHP's own
     * parsing keeps only the last one).
     *
     * @param array<array-key, mixed> $data
     * @throws OAuthError
     *
     * @psalm-mutation-free
     */
    public function request(Client $client, array $data): AuthorizationRequest
    {
        $text = static fn (string $key): string => is_string($data[$key] ?? null) ? $data[$key] : '';
        self::checkFlow($text('response_type'), $text('code_challenge_method'), $text('code_challenge'), $text('state'));
        $consent = new Consent($this->config);
        $resource = $consent->resource($client->clientId, $data['resource'] ?? null);

        return new AuthorizationRequest(
            $client,
            $text('redirect_uri'),
            $text('code_challenge'),
            $text('state'),
            $consent->scope($client->clientId, $text('scope')),
            $resource,
            isset($this->config->clients[$client->clientId]),
        );
    }

    /**
     * The fields of a raw query string (or form-encoded body), with a field that appears more than once (`resource`,
     * RFC 8707) as a list of its values; a field written once stays a string.
     *
     * @return array<string, string|list<string>>
     *
     * @psalm-pure
     */
    public static function query(string $query): array
    {
        $values = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair !== '') {
                $parts = explode('=', $pair, 2);
                // appended in place: copying the list for each value would make a small body cost seconds
                $values[urldecode($parts[0])][] = urldecode($parts[1] ?? '');
            }
        }

        return array_map(static fn (array $list): string|array => count($list) === 1 ? $list[0] : $list, $values);
    }

    /**
     * The resource URLs a request names (a string, possibly space-separated, or a list of strings), without a
     * trailing slash, each once.
     *
     * @return list<string>
     *
     * @psalm-pure
     */
    public static function resources(mixed $sent): array
    {
        $values = is_array($sent) ? array_filter($sent, is_string(...)) : (is_string($sent) ? [$sent] : []);
        $urls = [];
        foreach ($values as $value) {
            foreach (explode(' ', $value) as $url) {
                $url = rtrim($url, '/');
                if ($url !== '') {
                    $urls[$url] = true; // a key, so a long list costs no more than its length
                }
            }
        }

        return array_map(strval(...), array_keys($urls));
    }

    /**
     * The code flow with PKCE S256, and a state of sane length.
     *
     * @throws OAuthError
     *
     * @psalm-pure
     */
    private static function checkFlow(string $responseType, string $method, string $challenge, string $state): void
    {
        if ($responseType !== 'code') {
            throw new OAuthError('unsupported_response_type', 'Only the authorization code flow is supported');
        }
        if ($method !== 'S256' || preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $challenge) !== 1) {
            throw new OAuthError('invalid_request', 'PKCE with code_challenge_method S256 is required');
        }
        if (strlen($state) > 500) {
            throw new OAuthError('invalid_request', 'state is too long');
        }
    }

    /**
     * The account $subject approved: a single-use code, as the address to send the browser back to. $scope grants
     * less than the request asked (a consent page's "read only"): it may only narrow the requested scope
     * (OAuthConfig::narrows(), impliedScopes included), never widen it. $data is what the page lets the user choose
     * for this connection (e.g. which companies it may change): it goes with the code into the connection, where
     * McpApplication::tools() reads it as Grant::$data; it never reaches the app.
     *
     * @param array<array-key, mixed> $data JSON-serialisable, at most MAX_DATA bytes as JSON
     * @throws RandomException
     * @throws OAuthError when $scope is not within the requested scope, or the browser's request is not a POST from
     *     a page of this site (403): another site could otherwise approve its own app for whoever opens it
     * @throws InvalidArgumentException when $data is not JSON-serialisable or too large
     */
    public function approve(
        AuthorizationRequest $request,
        string $subject,
        ?string $scope = null,
        array $data = [],
    ): string {
        $this->checkAnswer();
        Consent::checkData($data);
        $granted = new Consent($this->config)->narrowed($request->scope, $scope);
        $code = bin2hex(random_bytes(32));
        $this->store->addCode(hash('sha256', $code), [
            'client'       => $request->client->id,
            'subject'      => $subject,
            'redirect_uri' => $request->redirectUri,
            'challenge'    => $request->codeChallenge,
            'scope'        => $granted,
            'resource'     => $request->resource,
            'data'         => $data,
        ], $this->config->codeTtl);
        $this->store->clientApproved($request->client->id);

        return $this->back($request->redirectUri, ['code' => $code, 'state' => $request->state]);
    }

    /**
     * @throws OAuthError
     */
    private function checkAnswer(): void
    {
        if ($this->http === null) {
            return;
        }
        $origin = rtrim(strtolower((string) $this->http->getHeader('Origin')), '/');
        $own = $this->http->csrfVerified || Csrf::isSameOrigin($this->http)
            || $origin === Csrf::origin($this->config->issuer);
        if ($this->http->method !== 'POST' || ! $own) {
            throw new OAuthError('invalid_request', 'Answer with the form on this page', 403);
        }
    }

    /**
     * Where to send the browser back with an error (declined, or an invalid request).
     *
     * @psalm-mutation-free
     */
    public function refusal(string $redirectUri, string $state, string $error, string $description = ''): string
    {
        return $this->back($redirectUri, ['error' => $error, 'error_description' => $description, 'state' => $state]);
    }

    /**
     * $redirectUri with the answer's parameters (empty ones left out) and the issuer (RFC 9207).
     *
     * @param array<string, string> $params
     *
     * @psalm-mutation-free
     */
    private function back(string $redirectUri, array $params): string
    {
        $params = array_filter($params, static fn (string $value): bool => $value !== '')
            + ['iss' => $this->config->issuer];

        return $redirectUri . (str_contains($redirectUri, '?') ? '&' : '?') . http_build_query($params);
    }
}
