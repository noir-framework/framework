<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

/**
 * An authorization code request with PKCE (S256 only), as clients send it to the consent page, once checked.
 * $resource holds the resource URLs the tokens will be for, space-separated (resources()). fields() is what the
 * consent form carries back on approval. $firstParty: the app is the project's own (OAuthConfig::$clients), so the page
 * may ask for one click ("Sign in to <app>?") instead of listing what the app may do.
 */
final readonly class AuthorizationRequest
{
    public const array FIELDS = [
        'response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope',
        'resource',
    ];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public Client $client,
        public string $redirectUri,
        public string $codeChallenge,
        public string $state,
        public string $scope,
        public string $resource,
        public bool $firstParty = false,
    ) {
    }

    /**
     * The host the code goes to when the user approves, for the consent page: show it, since the app chose its name
     * itself. Without a host (an app's own scheme) the whole address.
     *
     * @psalm-mutation-free
     */
    public function redirectHost(): string
    {
        $host = parse_url($this->redirectUri, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : $this->redirectUri;
    }

    /**
     * The resource URLs the tokens will be for.
     *
     * @return list<string>
     *
     * @psalm-mutation-free
     */
    public function resources(): array
    {
        return array_values(array_filter(explode(' ', $this->resource)));
    }

    /**
     * The request's fields, for the consent form to send back.
     *
     * @return array<string, string>
     *
     * @psalm-mutation-free
     */
    public function fields(): array
    {
        return [
            'response_type'         => 'code',
            'client_id'             => $this->client->clientId,
            'redirect_uri'          => $this->redirectUri,
            'code_challenge'        => $this->codeChallenge,
            'code_challenge_method' => 'S256',
            'state'                 => $this->state,
            'scope'                 => $this->scope,
            'resource'              => $this->resource,
        ];
    }
}
