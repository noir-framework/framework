<?php

declare(strict_types=1);

namespace Noirapi\Lib\SignIn;

/**
 * New tokens for a signed-in app, from its refresh token (the same for both ways of signing in). A server that rotates
 * refresh tokens sends a new one each time; keep what comes back (TokenStore::save).
 *
 * @psalm-api
 */
final readonly class TokenRefresh
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(private SignInConfig $config, private Transport $transport = new CurlTransport())
    {
    }

    /**
     * @throws SignInError `invalid_grant` when the refresh token is no longer good: sign in again
     *
     * @psalm-impure
     */
    public function refresh(Tokens $tokens, ?int $now = null): Tokens
    {
        if ($tokens->refreshToken === null) {
            throw new SignInError('invalid_grant', 'No refresh token: sign in again');
        }
        $form = array_filter([
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens->refreshToken,
            'client_id' => $this->config->clientId,
            'resource' => $this->config->resource,
        ], static fn (string $value): bool => $value !== '');
        $fresh = Tokens::fromAnswer(TokenAnswer::json($this->transport->post($this->config->tokenUrl, $form)), $now ?? time());

        // a server that does not rotate keeps the old refresh token good
        return $fresh->refreshToken !== null
            ? $fresh
            : new Tokens($fresh->accessToken, $tokens->refreshToken, $fresh->expiresAt, $fresh->scope);
    }
}
