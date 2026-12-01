<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

/**
 * Where the device flow (RFC 8628) keeps its requests while users answer them: a Store's devices()
 * (HasDeviceStore). Device codes and user codes arrive and are kept as SHA-256 hashes only (a user code normalised
 * first: DeviceAuthorization::normalize()).
 */
interface DeviceStore
{
    /**
     * A new request, PENDING until $code->expiresAt. Requests that expired over an hour ago may be deleted here.
     */
    public function addDevice(string $deviceHash, string $userCodeHash, DeviceCode $code): void;

    /** The PENDING, unexpired request with this user code hash. */
    public function pendingDevice(string $userCodeHash): ?DeviceCode;

    /**
     * The account $subject approved the PENDING, unexpired request with this user code hash, for $scope, with the
     * approval page's $data. False when there is no such request (unknown, expired, or answered already).
     *
     * @param array<array-key, mixed> $data
     */
    public function approveDevice(string $userCodeHash, string $subject, string $scope, array $data): bool;

    /** The user declined the PENDING, unexpired request with this user code hash; false as for approveDevice(). */
    public function denyDevice(string $userCodeHash): bool;

    /**
     * The request with this device code hash, expired or not, and the time of the app's previous poll (null for the
     * first). Notes $now as the time of this poll.
     *
     * @return array{DeviceCode, ?int}|null
     */
    public function pollDevice(string $deviceHash, int $now): ?array;

    /** The app polled too fast: 5 seconds more between its polls from now on (RFC 8628 section 3.5, slow_down). */
    public function slowDevice(string $deviceHash): void;

    /**
     * Removes the APPROVED request with this device code hash, as its tokens are issued: true for the one caller
     * that removed it (of two polls with one device code only one gets tokens).
     */
    public function takeDevice(string $deviceHash): bool;
}
