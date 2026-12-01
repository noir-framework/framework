<?php

declare(strict_types=1);

namespace Noirapi\Lib\SignIn;

use Noirapi\Lib\Session;

/**
 * Signing in with a code (OAuth 2.0 Device Authorization Grant, RFC 8628): start() asks the server for a code to show
 * with its link (which the desktop shell opens in the browser, as any outside link); poll() asks for the tokens until
 * the user approves, refuses or the code expires (docs/sign-in.md). The device code stays in the session, never in the
 * page.
 *
 * @psalm-api
 */
final readonly class DeviceSignIn
{
    private const string SESSION = 'noirapi_sign_in';
    private const string GRANT = 'urn:ietf:params:oauth:grant-type:device_code';

    /**
     * @psalm-mutation-free
     */
    public function __construct(private SignInConfig $config, private Transport $transport = new CurlTransport())
    {
    }

    /**
     * A new code, for the page: what to show (`user_code`), where (`verification_uri`, and the link with the code in
     * it when the server gives one) and for how many seconds.
     *
     * @return array{user_code: string, verification_uri: string, verification_uri_complete: ?string, expires_in: int}
     * @throws SignInError
     *
     * @psalm-impure
     */
    public function start(?int $now = null): array
    {
        [$shown, $pending] = $this->request($now ?? time());
        Session::set(self::SESSION, 'device', $pending);

        return $shown;
    }

    /**
     * One poll: the tokens, or how many seconds to wait before the next poll.
     *
     * @throws SignInError `expired_token`, `access_denied`, or no code waiting
     *
     * @psalm-impure
     */
    public function poll(?int $now = null): Tokens|int
    {
        $pending = Session::get(self::SESSION, 'device');
        if (! is_array($pending)) {
            throw new SignInError('invalid_request', 'No sign-in is waiting');
        }
        try {
            [$result, $pending] = $this->check($pending, $now ?? time());
        } catch (SignInError $error) {
            Session::remove(self::SESSION, 'device');

            throw $error;
        }
        if ($result instanceof Tokens) {
            Session::remove(self::SESSION, 'device');
        } else {
            Session::set(self::SESSION, 'device', $pending);
        }

        return $result;
    }

    /**
     * start() without the session: what to show, and what to keep for check().
     *
     * @return array{
     *     array{user_code: string, verification_uri: string, verification_uri_complete: ?string, expires_in: int},
     *     array{device_code: string, interval: int, expires_at: int, next_at: int}
     * }
     * @throws SignInError
     *
     * @psalm-impure
     */
    public function request(int $now): array
    {
        $form = array_filter([
            'client_id' => $this->config->clientId,
            'scope' => $this->config->scope,
            'resource' => $this->config->resource,
        ], static fn (string $value): bool => $value !== '');
        $json = TokenAnswer::json($this->transport->post($this->config->deviceUrl, $form));
        $text = static fn (string $key): string => is_string($json[$key] ?? null) ? (string) $json[$key] : '';
        $number = static fn (string $key, int $default): int => is_int($json[$key] ?? null) ? (int) $json[$key] : $default;
        if ($text('device_code') === '' || $text('user_code') === '' || $text('verification_uri') === '') {
            throw new SignInError('invalid_response', 'The server sent no device code, user code or verification URI');
        }
        $expiresIn = min($number('expires_in', 600), 1800);
        $interval = max($number('interval', 5), 1);

        return [
            [
                'user_code' => $text('user_code'),
                'verification_uri' => $text('verification_uri'),
                'verification_uri_complete' => $text('verification_uri_complete') !== '' ? $text('verification_uri_complete') : null,
                'expires_in' => $expiresIn,
            ],
            ['device_code' => $text('device_code'), 'interval' => $interval, 'expires_at' => $now + $expiresIn, 'next_at' => $now],
        ];
    }

    /**
     * poll() without the session: the tokens or the seconds to wait, and what to keep for the next poll. It never
     * asks the server sooner than the interval allows (RFC 8628 §3.5); `slow_down` adds 5 s to it.
     *
     * @param array<array-key, mixed> $pending
     * @return array{Tokens|int, array<array-key, mixed>}
     * @throws SignInError
     *
     * @psalm-impure
     */
    public function check(array $pending, int $now): array
    {
        $number = static fn (string $key, int $default): int => is_int($pending[$key] ?? null) ? (int) $pending[$key] : $default;
        $deviceCode = is_string($pending['device_code'] ?? null) ? (string) $pending['device_code'] : '';
        if ($deviceCode === '' || $now >= $number('expires_at', 0)) {
            throw new SignInError('expired_token', 'The code has expired: start again');
        }
        if ($now < $number('next_at', 0)) {
            return [$number('next_at', 0) - $now, $pending];
        }
        try {
            $json = TokenAnswer::json($this->transport->post($this->config->tokenUrl, [
                'grant_type' => self::GRANT,
                'device_code' => $deviceCode,
                'client_id' => $this->config->clientId,
            ]));
        } catch (SignInError $error) {
            $interval = self::wait($error, $number('interval', 5));

            return [$interval, ['interval' => $interval, 'next_at' => $now + $interval] + $pending];
        }

        return [Tokens::fromAnswer($json, $now), $pending];
    }

    /**
     * The interval after an answer without tokens: the same while pending, 5 s more for `slow_down` (RFC 8628 §3.5).
     *
     * @throws SignInError any other error: the sign-in is over
     *
     * @psalm-impure
     */
    private static function wait(SignInError $error, int $interval): int
    {
        return match ($error->error) {
            'authorization_pending' => $interval,
            'slow_down' => $interval + 5,
            default => throw $error,
        };
    }
}
