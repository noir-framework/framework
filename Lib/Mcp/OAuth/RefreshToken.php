<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use Random\RandomException;
use SensitiveParameter;

/**
 * Refresh tokens (64 hex digits) that show which connection they were for, also after they were replaced. The first
 * half stays the same for the connection's life, the second is new in every token (128 random bits each). The stored
 * hash has a half for each, so a connection is found from any of its older tokens by the start of its hash, without
 * keeping those.
 */
final class RefreshToken
{
    /**
     * Seconds after a refresh in which the replaced token is only refused: an app that refreshed twice at once, or
     * lost the answer and tries again, is no thief.
     */
    private const int REUSE_GRACE = 30;
    private const string FORMAT = '/^[0-9a-f]{64}$/D';

    /**
     * A new token; with $previous, the next one of the same connection.
     *
     * @throws RandomException
     */
    public static function next(#[SensitiveParameter] ?string $previous = null): string
    {
        return ($previous === null ? bin2hex(random_bytes(16)) : substr($previous, 0, 32)) . bin2hex(random_bytes(16));
    }

    /**
     * The first token of the connection made from an authorization code. Its first half comes from the code and its PKCE
     * verifier, so when both are used again, endReused() finds that connection although the code is gone.
     *
     * @throws RandomException
     */
    public static function first(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): string
    {
        return self::next(hash('sha256', $code . '.' . $verifier));
    }

    /**
     * What the store keeps of $token: the connection's part, family(), and the token's own, 32 hex digits each.
     *
     * @psalm-pure
     */
    public static function hash(#[SensitiveParameter] string $token): string
    {
        return self::family($token) . substr(hash('sha256', $token), 0, 32);
    }

    /**
     * What the stored hashes of all tokens of $token's connection start with.
     *
     * @psalm-pure
     */
    public static function family(#[SensitiveParameter] string $token): string
    {
        return substr(hash('sha256', substr($token, 0, 32)), 0, 32);
    }

    /**
     * The connection whose current refresh token is $sent (null: none), and the hash it is stored under.
     *
     * @return array{?Grant, string}
     */
    public static function find(Store $store, #[SensitiveParameter] string $sent): array
    {
        $hash = self::hash($sent);
        if (preg_match(self::FORMAT, $sent) !== 1) {
            return [null, $hash];
        }
        $grant = $store->grantByRefresh($hash);
        if ($grant !== null) {
            return [$grant, $hash];
        }
        // a token from before 2.16 is stored as its plain SHA-256
        $hash = hash('sha256', $sent);

        return [$store->grantByRefresh($hash), $hash];
    }

    /**
     * Ends app $clientId's connection $sent was a refresh token of, unless it was refreshed just now.
     *
     * @param int $refreshTtl the lifetime of the app's refresh tokens: tells when the current one was issued
     * @param int $grace seconds after a refresh in which the connection stays
     */
    public static function endReused(
        Store $store,
        #[SensitiveParameter] string $sent,
        int $clientId,
        int $refreshTtl,
        int $grace = self::REUSE_GRACE,
    ): void {
        if ($store instanceof EndsReused && preg_match(self::FORMAT, $sent) === 1) {
            $store->endReused(self::family($sent), $clientId, time() + $refreshTtl - $grace);
        }
    }
}
