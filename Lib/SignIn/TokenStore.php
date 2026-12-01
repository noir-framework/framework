<?php

declare(strict_types=1);

namespace Noirapi\Lib\SignIn;

use JsonException;
use Noirapi\Config;
use Noirapi\Exceptions\ConfigException;
use Noirapi\Lib\WritableRoot;
use Random\RandomException;
use RuntimeException;
use SensitiveParameter;
use SodiumException;

/**
 * Where a desktop app keeps its sign-in: one file in its data folder (data/sign-in.tokens), sealed with sodium's
 * secretbox under a key derived from the app's per-install secret (`app_secret_key`; on the desktop shell that is
 * data\secret.key, itself under DPAPI on Windows). Not the system's credential store: the same everywhere, and Linux's
 * Secret Service is not always running. A file that does not open (another key, changed bytes) reads as signed out.
 *
 * @psalm-api
 */
final readonly class TokenStore
{
    private string $key;

    /**
     * @param string $secret at least 32 bytes
     * @throws ConfigException
     * @throws SodiumException
     *
     * @psalm-mutation-free
     */
    public function __construct(private string $file, #[SensitiveParameter] string $secret)
    {
        if (strlen($secret) < 32) {
            throw new ConfigException('The sign-in token store needs a secret of at least 32 bytes');
        }
        $this->key = sodium_crypto_generichash('noirapi sign-in tokens', $secret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    /**
     * The app's store: data/sign-in.tokens under the writable root, keyed by `app_secret_key`.
     *
     * @throws ConfigException without a usable app_secret_key
     * @throws SodiumException
     *
     * @psalm-impure
     */
    public static function forApp(): self
    {
        $secret = Config::get('app_secret_key');
        if (! is_string($secret)) {
            throw new ConfigException('app_secret_key is not configured');
        }
        $decoded = base64_decode($secret, true);

        return new self(
            WritableRoot::get() . '/data/sign-in.tokens',
            is_string($decoded) && strlen($decoded) >= 32 ? $decoded : $secret,
        );
    }

    /**
     * @throws RandomException
     * @throws SodiumException
     * @throws JsonException
     *
     * @psalm-impure
     */
    public function save(Tokens $tokens): void
    {
        $plain = json_encode([
            'access_token' => $tokens->accessToken,
            'refresh_token' => $tokens->refreshToken,
            'expires_at' => $tokens->expiresAt,
            'scope' => $tokens->scope,
        ], JSON_THROW_ON_ERROR);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $sealed = $nonce . sodium_crypto_secretbox($plain, $nonce, $this->key);
        $dir = dirname($this->file);
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create ' . $dir);
        }
        $tmp = $this->file . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (file_put_contents($tmp, base64_encode($sealed)) === false || ! rename($tmp, $this->file)) {
            if (is_file($tmp)) {
                unlink($tmp);
            }

            throw new RuntimeException('Cannot write ' . $this->file);
        }
    }

    /**
     * The saved sign-in, or null (none, or a file this key does not open).
     *
     * @psalm-impure
     */
    public function load(): ?Tokens
    {
        $json = $this->open();
        $text = static fn (string $key): string => is_string($json[$key] ?? null) ? (string) $json[$key] : '';
        if ($json === null || $text('access_token') === '') {
            return null;
        }

        return new Tokens(
            $text('access_token'),
            $text('refresh_token') !== '' ? $text('refresh_token') : null,
            is_int($json['expires_at'] ?? null) ? (int) $json['expires_at'] : 0,
            $text('scope'),
        );
    }

    /**
     * The file's JSON, or null when there is none or this key does not open it.
     *
     * @return array<array-key, mixed>|null
     *
     * @psalm-impure
     */
    private function open(): ?array
    {
        $text = is_file($this->file) ? file_get_contents($this->file) : false;
        $sealed = is_string($text) ? base64_decode($text, true) : false;
        if (! is_string($sealed) || strlen($sealed) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        try {
            $plain = sodium_crypto_secretbox_open(
                substr($sealed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($sealed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $this->key,
            );
            $json = is_string($plain) ? json_decode($plain, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (SodiumException | JsonException) {
            return null;
        }

        return is_array($json) ? $json : null;
    }

    /**
     * Signs out: the file goes.
     *
     * @psalm-impure
     */
    public function clear(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }
}
