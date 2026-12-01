<?php

declare(strict_types=1);

namespace Noirapi\Lib\SignIn;

use JsonException;

/**
 * A token or device endpoint's answer: its JSON, or the OAuth error in it as a SignInError.
 *
 * @internal
 */
final class TokenAnswer
{
    /**
     * The JSON of a successful answer.
     *
     * @param array{int, string} $reply the status and the body (Transport::post)
     * @return array<array-key, mixed>
     * @throws SignInError the server's error (`error`, `error_description`), or why there was no answer
     *
     * @psalm-pure
     */
    public static function json(array $reply): array
    {
        [$status, $body] = $reply;
        if ($status === 0) {
            throw new SignInError('unreachable', $body);
        }
        try {
            $json = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $json = null;
        }
        if (! is_array($json)) {
            throw new SignInError('invalid_response', "HTTP $status, not JSON");
        }
        if ($status !== 200 || isset($json['error'])) {
            $error = is_string($json['error'] ?? null) ? (string) $json['error'] : 'server_error';
            $description = is_string($json['error_description'] ?? null) ? (string) $json['error_description'] : '';

            throw new SignInError($error, $description);
        }

        return $json;
    }
}
