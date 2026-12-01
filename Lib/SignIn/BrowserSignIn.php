<?php

declare(strict_types=1);

namespace Noirapi\Lib\SignIn;

use Noirapi\Lib\Response;
use Noirapi\Lib\Session;
use Random\RandomException;

/**
 * Signing in in the system browser (OAuth 2.1 authorization code with PKCE and a loopback redirect, RFC 8252),
 * carried by the desktop shell: start() answers the window's request with the authorization URL in
 * X-Noirapi-Sign-In; the shell opens it in the browser, listens on 127.0.0.1 and sends the window to the return path
 * with `code`, `state` and `redirect_uri` (or `error`); finish() checks `state` and exchanges the code
 * (docs/sign-in.md).
 *
 * @psalm-api
 */
final readonly class BrowserSignIn
{
    public const string HEADER = 'X-Noirapi-Sign-In';
    public const string RETURN_HEADER = 'X-Noirapi-Sign-In-Return';
    private const string SESSION = 'noirapi_sign_in';
    private const string LOOPBACK = '#^http://127\.0\.0\.1:\d{1,5}/cb$#';

    /**
     * @psalm-mutation-free
     */
    public function __construct(private SignInConfig $config, private Transport $transport = new CurlTransport())
    {
    }

    /**
     * A new sign-in: the authorization URL (no redirect_uri: the shell adds its own), its state and PKCE verifier.
     *
     * @return array{url: string, state: string, verifier: string}
     * @throws RandomException
     *
     * @psalm-impure
     */
    public function begin(): array
    {
        $state = bin2hex(random_bytes(16));
        $verifier = self::base64url(random_bytes(32));
        $query = array_filter([
            'response_type' => 'code',
            'client_id' => $this->config->clientId,
            'scope' => $this->config->scope,
            'resource' => $this->config->resource,
            'state' => $state,
            'code_challenge' => self::base64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ], static fn (string $value): bool => $value !== '');
        $url = $this->config->authorizeUrl;
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return ['url' => $url, 'state' => $state, 'verifier' => $verifier];
    }

    /**
     * The window's answer that starts the sign-in: the shell's two headers on $response (its body stays: a page such
     * as "Continue in your browser"); the state and verifier wait in the session.
     *
     * @throws RandomException
     *
     * @psalm-impure
     */
    public function start(Response $response): Response
    {
        $begun = $this->begin();
        Session::set(self::SESSION, 'browser', ['state' => $begun['state'], 'verifier' => $begun['verifier']]);

        return $response
            ->addHeader(self::HEADER, $begun['url'])
            ->addHeader(self::RETURN_HEADER, $this->config->returnPath);
    }

    /**
     * The return path's request: its query ($_GET) for the tokens. A sign-in is finished once, success or not.
     *
     * @param array<array-key, mixed> $query
     * @throws SignInError
     *
     * @psalm-impure
     */
    public function finish(array $query, ?int $now = null): Tokens
    {
        $pending = Session::get(self::SESSION, 'browser');
        Session::remove(self::SESSION, 'browser');

        return $this->complete($query, is_array($pending) ? $pending : null, $now ?? time());
    }

    /**
     * finish() with the waiting sign-in given: checks `state`, then exchanges the code with the PKCE verifier and the
     * redirect the shell used.
     *
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed>|null $pending ['state' => …, 'verifier' => …]
     * @throws SignInError
     *
     * @psalm-impure
     */
    public function complete(array $query, ?array $pending, int $now): Tokens
    {
        $field = static fn (array $from, string $key): string => is_string($from[$key] ?? null) ? (string) $from[$key] : '';
        if ($pending === null || $field($pending, 'state') === '') {
            throw new SignInError('invalid_request', 'No sign-in is waiting');
        }
        if (! hash_equals($field($pending, 'state'), $field($query, 'state'))) {
            throw new SignInError('invalid_request', 'The answer is not for the sign-in that is waiting');
        }
        if ($field($query, 'error') !== '') {
            throw new SignInError($field($query, 'error'), $field($query, 'error_description'));
        }
        $redirect = $field($query, 'redirect_uri');
        if ($field($query, 'code') === '' || preg_match(self::LOOPBACK, $redirect) !== 1) {
            throw new SignInError('invalid_request', 'The answer has no code, or not the shell\'s loopback redirect');
        }
        $form = array_filter([
            'grant_type' => 'authorization_code',
            'code' => $field($query, 'code'),
            'redirect_uri' => $redirect,
            'client_id' => $this->config->clientId,
            'code_verifier' => $field($pending, 'verifier'),
            'resource' => $this->config->resource,
        ], static fn (string $value): bool => $value !== '');

        return Tokens::fromAnswer(TokenAnswer::json($this->transport->post($this->config->tokenUrl, $form)), $now);
    }

    /**
     * @psalm-pure
     */
    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
