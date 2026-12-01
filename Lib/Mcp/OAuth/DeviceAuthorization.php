<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use LogicException;
use Random\RandomException;
use SensitiveParameter;

/**
 * The OAuth 2.0 Device Authorization Grant (RFC 8628), the app's side: an app that signs in without a browser of its
 * own (or without a loopback redirect) asks the device authorization endpoint for codes (issue()), shows the user a
 * short code and a URL, and polls the token endpoint (redeem(), through Tokens) while the user answers on the
 * project's own page (DeviceApproval).
 *
 * Off unless OAuthConfig::$devicePath names that page, and then only for first-party clients with `device: true`.
 */
final readonly class DeviceAuthorization
{
    public const string GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:device_code';
    /** Seconds an app waits between polls, until slow_down adds 5. */
    public const int INTERVAL = 5;
    /** RFC 8628 section 6.1: 20 consonants, no vowels (no words), no look-alikes. */
    public const string ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';

    private DeviceStore $devices;

    /**
     * @param Store $store keeps the requests in its devices()
     * @throws LogicException when $store keeps no device codes (not a HasDeviceStore)
     */
    public function __construct(private OAuthConfig $config, private Store $store)
    {
        $this->devices = self::deviceStore($store);
    }

    /**
     * Where $store keeps the device flow's requests.
     *
     * @throws LogicException when it keeps none (not a HasDeviceStore)
     */
    public static function deviceStore(Store $store): DeviceStore
    {
        if (! $store instanceof HasDeviceStore) {
            throw new LogicException('The device flow needs a store that keeps device codes: ' . $store::class
                . ' does not implement HasDeviceStore');
        }

        return $store->devices();
    }

    /**
     * The device authorization endpoint (RFC 8628 section 3.1) for the form fields $post (client_id, scope,
     * resource; `resource` may be a list: Authorization::query()) from a device at $deviceIp.
     *
     * @param array<array-key, mixed> $post
     * @param ?string $authorization the Authorization header (HTTP Basic: its user name is the client_id)
     * @return array<string, string|int>
     * @throws OAuthError
     * @throws RandomException
     */
    public function issue(array $post, #[SensitiveParameter] ?string $authorization, string $deviceIp): array
    {
        $clientId = self::clientId($post, $authorization);
        $client = $this->client($clientId);
        $consent = new Consent($this->config);
        $resource = $consent->resource($clientId, $post['resource'] ?? null);
        $scope = $consent->scope($clientId, is_string($post['scope'] ?? null) ? $post['scope'] : '');
        $deviceCode = bin2hex(random_bytes(32));
        $userCode = self::userCode();
        $now = time();
        $this->devices->addDevice(
            hash('sha256', $deviceCode),
            hash('sha256', $userCode),
            new DeviceCode($client, $scope, $resource, $deviceIp, $now, $now + $this->config->deviceTtl),
        );
        $page = $this->config->issuer . $this->config->devicePath;

        return [
            'device_code'               => $deviceCode,
            'user_code'                 => self::format($userCode),
            'verification_uri'          => $page,
            'verification_uri_complete' => $page . (str_contains($page, '?') ? '&' : '?') . 'user_code='
                . self::format($userCode),
            'expires_in'                => $this->config->deviceTtl,
            'interval'                  => self::INTERVAL,
        ];
    }

    /**
     * The token endpoint's answer to app $client polling with $deviceCode (RFC 8628 section 3.4): the approved
     * request, removed as it is read (one use), or the error for this poll (section 3.5).
     *
     * @throws OAuthError unsupported_grant_type, unauthorized_client, invalid_grant, expired_token, access_denied,
     *     authorization_pending, slow_down
     */
    public function redeem(Client $client, #[SensitiveParameter] string $deviceCode): DeviceCode
    {
        $this->allows($client->clientId);
        $hash = hash('sha256', $deviceCode);
        $now = time();
        $polled = preg_match('/^[0-9a-f]{64}$/', $deviceCode) === 1 ? $this->devices->pollDevice($hash, $now) : null;
        if ($polled === null || $polled[0]->client->id !== $client->id) {
            throw new OAuthError('invalid_grant', 'The device code is unknown, already used or not for this app');
        }
        $this->checkAnswer($polled[0], $polled[1], $now, $hash);
        if (! $this->devices->takeDevice($hash)) {
            throw new OAuthError('invalid_grant', 'The device code was already used');
        }

        return $polled[0];
    }

    /**
     * A user code as typed, upper case without the dash (or spaces), or null when it cannot be one.
     *
     * @psalm-pure
     */
    public static function normalize(string $userCode): ?string
    {
        $code = (string) preg_replace('/[\s-]+/', '', strtoupper($userCode));

        return preg_match('/^[' . self::ALPHABET . ']{8}$/D', $code) === 1 ? $code : null;
    }

    /**
     * A normalised user code as the user sees it: XXXX-XXXX.
     *
     * @psalm-pure
     */
    public static function format(string $code): string
    {
        return substr($code, 0, 4) . '-' . substr($code, 4);
    }

    /**
     * That the server offers the device flow, and to app $clientId.
     *
     * @throws OAuthError
     *
     * @psalm-mutation-free
     */
    private function allows(string $clientId): void
    {
        if ($this->config->devicePath === '') {
            throw new OAuthError('unsupported_grant_type', 'This server does not offer the device flow');
        }
        if (! ($this->config->clients[$clientId]->device ?? false)) {
            throw new OAuthError('unauthorized_client', 'This app may not use the device flow');
        }
    }

    /**
     * The first-party app $clientId, when it may use the device flow (its row in the store, written if new).
     *
     * @throws OAuthError
     */
    private function client(string $clientId): Client
    {
        $firstParty = $this->config->clients[$clientId] ?? null;
        if ($firstParty === null && $this->store->client($clientId) === null) {
            throw new OAuthError('invalid_client', 'Unknown app', 401);
        }
        $this->allows($clientId);

        // allows() let only a first-party app through.
        return ($firstParty ?? throw new OAuthError('unauthorized_client', 'Not a first-party app'))
            ->stored($this->store);
    }

    /**
     * The poll's error while the request is not approved: expired, denied, or still pending (too soon after the
     * previous poll at $previous: slow_down, and 5 seconds more between polls from now on).
     *
     * @throws OAuthError
     */
    private function checkAnswer(DeviceCode $code, ?int $previous, int $now, string $hash): void
    {
        if ($code->expiresAt <= $now) {
            throw new OAuthError('expired_token', 'The device code expired: start again');
        }
        if ($code->status === DeviceCode::DENIED) {
            throw new OAuthError('access_denied', 'The user declined');
        }
        if ($code->status !== DeviceCode::PENDING) {
            return;
        }
        if ($previous !== null && $now - $previous < $code->interval) {
            $this->devices->slowDevice($hash);
            throw new OAuthError('slow_down', 'Poll every ' . ($code->interval + 5) . ' seconds');
        }
        throw new OAuthError('authorization_pending', 'The user has not answered yet');
    }

    /**
     * The client_id of the form or, for HTTP Basic client authentication, of the Authorization header.
     *
     * @param array<array-key, mixed> $post
     *
     * @psalm-pure
     */
    private static function clientId(array $post, #[SensitiveParameter] ?string $authorization): string
    {
        if ($authorization !== null && str_starts_with(strtolower($authorization), 'basic ')) {
            $decoded = base64_decode(substr($authorization, 6), true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                return urldecode(explode(':', $decoded, 2)[0]);
            }
        }

        return is_string($post['client_id'] ?? null) ? $post['client_id'] : '';
    }

    /**
     * 8 random letters of ALPHABET (34 bits), normalised (format() shows it).
     *
     * @throws RandomException
     */
    private static function userCode(): string
    {
        $code = '';
        while (strlen($code) < 8) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }
}
