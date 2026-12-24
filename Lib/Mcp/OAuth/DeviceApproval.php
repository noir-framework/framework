<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use InvalidArgumentException;
use Noirapi\Exceptions\TooManyRequestsException;
use Noirapi\Lib\RateLimit\RateLimit;
use Noirapi\Lib\Request;
use Noirapi\Lib\Security\Csrf;

/**
 * The device flow (RFC 8628) on the project's own page (OAuthConfig::$devicePath), behind its own sign-in: pending()
 * finds the request by the code the user typed (or that verification_uri_complete filled in), the page shows it, and
 * approve() or deny() answers it.
 *
 * Against phishing (RFC 8628 section 5.4): the page shows the app's name, the IP address of the device that asked
 * and the time it asked (DeviceRequest); approve() and deny() only take a POST with the framework's CSRF token, so a
 * link can only fill in the code; and pending() is rate limited per client IP (`oauth_device`).
 */
final readonly class DeviceApproval
{
    /** The rate limit of user code lookups, per client IP (a built-in default, RateLimit::DEFAULTS). */
    public const string RATE_LIMIT = 'oauth_device';

    private DeviceStore $devices;

    /**
     * @param Store $store keeps the requests in its devices(): a HasDeviceStore, else
     *     DeviceAuthorization::deviceStore() throws a LogicException
     */
    public function __construct(private OAuthConfig $config, Store $store)
    {
        $this->devices = DeviceAuthorization::deviceStore($store);
    }

    /**
     * The pending request whose user code the user typed ($userCode: any case, with or without the dash), or null
     * (no such code, expired, or answered already). Each call counts against rate limit `oauth_device` for the
     * request's client IP.
     *
     * @throws TooManyRequestsException when the limit is reached (Route answers 429)
     */
    public function pending(Request $request, mixed $userCode): ?DeviceRequest
    {
        RateLimit::for(self::RATE_LIMIT)->check(RateLimit::network($request->clientIp));
        $normalized = is_string($userCode) ? DeviceAuthorization::normalize($userCode) : null;
        if ($normalized === null) {
            return null;
        }
        $code = $this->devices->pendingDevice(hash('sha256', $normalized));
        if ($code === null) {
            return null;
        }

        return new DeviceRequest(
            DeviceAuthorization::format($normalized),
            $code->client,
            $code->scope,
            $code->resource,
            $code->deviceIp,
            $code->createdAt,
            $code->expiresAt,
            isset($this->config->clients[$code->client->clientId]),
        );
    }

    /**
     * The account $subject approved the request, answering the POST of the page's form ($request, with the
     * framework's CSRF token). $scope and $data as for Authorization::approve(): $scope may only narrow the request's
     * scope; $data goes into the connection as Grant::$data.
     *
     * @param array<array-key, mixed> $data JSON-serialisable, at most Authorization::MAX_DATA bytes as JSON
     * @throws OAuthError not a POST with the CSRF token (403), a wider scope (invalid_scope), or the request expired
     *     or was answered meanwhile (expired_token)
     * @throws InvalidArgumentException when $data is not JSON-serialisable or too large
     */
    public function approve(
        Request $request,
        DeviceRequest $device,
        string $subject,
        ?string $scope = null,
        array $data = [],
    ): void {
        self::checkForm($request);
        Consent::checkData($data);
        $granted = new Consent($this->config)->narrowed($device->scope, $scope);
        self::answered($this->devices->approveDevice(self::hash($device), $subject, $granted, $data));
    }

    /**
     * The user declined the request, answering the POST of the page's form ($request, with the CSRF token): the
     * app's next poll gets access_denied.
     *
     * @throws OAuthError not a POST with the CSRF token (403), or the request expired or was answered meanwhile
     */
    public function deny(Request $request, DeviceRequest $device): void
    {
        self::checkForm($request);
        self::answered($this->devices->denyDevice(self::hash($device)));
    }

    /**
     * The hash the store knows the request's user code by.
     *
     * @psalm-mutation-free
     */
    private static function hash(DeviceRequest $device): string
    {
        return hash('sha256', (string) DeviceAuthorization::normalize($device->userCode));
    }

    /**
     * That the store took the answer (the request was still pending).
     *
     * @throws OAuthError
     *
     * @psalm-pure
     */
    private static function answered(bool $taken): void
    {
        if (! $taken) {
            throw new OAuthError('expired_token', 'This code expired or was already answered');
        }
    }

    /**
     * A POST with the framework's CSRF token (checked here, or by Route when the project turned `csrf` on).
     *
     * @throws OAuthError
     *
     * @psalm-impure
     */
    private static function checkForm(Request $request): void
    {
        if ($request->method !== 'POST' || ! ($request->csrfVerified || Csrf::check($request))) {
            throw new OAuthError('invalid_request', 'Answer with the form on this page (a POST with its CSRF'
                . ' token)', 403);
        }
    }
}
