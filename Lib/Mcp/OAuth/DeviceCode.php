<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

/**
 * One device authorization request (RFC 8628) as a DeviceStore keeps it: the app that asked, the scope and resources
 * (space-separated URLs) its tokens will be for, the IP address and time of the request, when it expires, how many
 * seconds the app must wait between polls, and the account's answer: PENDING until the account approves it for
 * $subject (with the approval page's $data, as Authorization::approve() attaches it) or denies it.
 */
final readonly class DeviceCode
{
    public const string PENDING = 'pending';
    public const string APPROVED = 'approved';
    public const string DENIED = 'denied';

    /**
     * @param array<array-key, mixed> $data
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public Client $client,
        public string $scope,
        public string $resource,
        public string $deviceIp,
        public int $createdAt,
        public int $expiresAt,
        public int $interval = DeviceAuthorization::INTERVAL,
        public string $status = self::PENDING,
        public string $subject = '',
        public array $data = [],
    ) {
    }
}
