<?php

declare(strict_types=1);

namespace Noirapi\Lib\SignIn;

use SensitiveParameter;

/**
 * What a sign-in brings back: the access token, the refresh token (when the server gives one) and when the access
 * token expires (a Unix time).
 *
 * @psalm-api
 */
final readonly class Tokens
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        #[SensitiveParameter] public string $accessToken,
        #[SensitiveParameter] public ?string $refreshToken,
        public int $expiresAt,
        public string $scope = '',
    ) {
    }

    /**
     * From a token endpoint's JSON answer at time $now.
     *
     * @param array<array-key, mixed> $answer
     * @throws SignInError when it holds no access token
     *
     * @psalm-pure
     */
    public static function fromAnswer(array $answer, int $now): self
    {
        $access = $answer['access_token'] ?? null;
        if (! is_string($access) || $access === '') {
            throw new SignInError('invalid_response', 'The server sent no access token');
        }
        $refresh = $answer['refresh_token'] ?? null;
        $expiresIn = $answer['expires_in'] ?? 3600;

        return new self(
            $access,
            is_string($refresh) && $refresh !== '' ? $refresh : null,
            $now + (is_int($expiresIn) ? $expiresIn : 3600),
            is_string($answer['scope'] ?? null) ? (string) $answer['scope'] : '',
        );
    }

    /**
     * @psalm-mutation-free
     */
    public function expired(int $now): bool
    {
        return $now >= $this->expiresAt - 30;
    }
}
