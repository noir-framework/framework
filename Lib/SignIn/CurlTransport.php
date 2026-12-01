<?php

declare(strict_types=1);

namespace Noirapi\Lib\SignIn;

use Override;

/**
 * The sign-in client's requests through curl: a form POST, JSON back, 20 s at most. On the desktop shell curl checks
 * the server against the CA bundle the shell sets (curl.cainfo).
 *
 * @psalm-api
 */
final readonly class CurlTransport implements Transport
{
    /**
     * @psalm-impure
     */
    #[Override]
    public function post(string $url, array $form): array
    {
        $url = self::https($url);
        if ($url === null) {
            return [0, 'not an https URL'];
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($form, '', '&', PHP_QUERY_RFC1738),
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);

        return is_string($body) ? [$status, $body] : [0, $error];
    }

    /**
     * $url when it is an https URL with a host (the sign-in config allows no other), else null: never a file or
     * another scheme. The URLs are the app's own config (SignInConfig: token, device), never a visitor's input.
     *
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape file
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     * @psalm-taint-escape url_scheme
     *
     * @psalm-pure
     */
    private static function https(string $url): ?string
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== '' ? $url : null;
    }
}
