<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

/**
 * A pending device authorization request (RFC 8628), as the project's approval page gets it from
 * DeviceApproval::pending(): the app asking ($client->name), the IP address of the device that asked ($deviceIp) and
 * the time it asked ($requestedAt; show both, so the user can tell a request they did not start), the scope and
 * resources its tokens will be for and, as $userCode, the code the user typed, formatted XXXX-XXXX. fields() is what
 * the approval form carries back. $firstParty: the app is the project's own (OAuthConfig::$clients).
 */
final readonly class DeviceRequest
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public string $userCode,
        public Client $client,
        public string $scope,
        public string $resource,
        public string $deviceIp,
        public int $requestedAt,
        public int $expiresAt,
        public bool $firstParty = false,
    ) {
    }

    /**
     * The resource URLs the tokens will be for.
     *
     * @return list<string>
     *
     * @psalm-mutation-free
     */
    public function resources(): array
    {
        return array_values(array_filter(explode(' ', $this->resource)));
    }

    /**
     * The request's fields, for the approval form to send back.
     *
     * @return array<string, string>
     *
     * @psalm-mutation-free
     */
    public function fields(): array
    {
        return ['user_code' => $this->userCode];
    }
}
