<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use Override;

/**
 * MemoryStore's device flow requests (MemoryStore::devices()): nothing outlives the process.
 */
final class MemoryDeviceStore implements DeviceStore
{
    /** @var array<string, array{code: DeviceCode, polled: ?int}> by device code hash */
    private array $devices = [];
    /** @var array<string, string> device code hash by user code hash */
    private array $userCodes = [];

    #[Override]
    public function addDevice(string $deviceHash, string $userCodeHash, DeviceCode $code): void
    {
        $this->devices[$deviceHash] = ['code' => $code, 'polled' => null];
        $this->userCodes[$userCodeHash] = $deviceHash;
    }

    /**
     * @psalm-impure
     */
    #[Override]
    public function pendingDevice(string $userCodeHash): ?DeviceCode
    {
        return $this->devices[$this->pending($userCodeHash) ?? '']['code'] ?? null;
    }

    #[Override]
    public function approveDevice(string $userCodeHash, string $subject, string $scope, array $data): bool
    {
        return $this->decide($userCodeHash, DeviceCode::APPROVED, $subject, $scope, $data);
    }

    #[Override]
    public function denyDevice(string $userCodeHash): bool
    {
        return $this->decide($userCodeHash, DeviceCode::DENIED, '', '', []);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function decide(string $userCodeHash, string $status, string $subject, string $scope, array $data): bool
    {
        $hash = $this->pending($userCodeHash);
        if ($hash === null) {
            return false;
        }
        $code = $this->devices[$hash]['code'];
        $this->devices[$hash]['code'] = new DeviceCode(
            $code->client,
            $status === DeviceCode::APPROVED ? $scope : $code->scope,
            $code->resource,
            $code->deviceIp,
            $code->createdAt,
            $code->expiresAt,
            $code->interval,
            $status,
            $subject,
            $data,
        );

        return true;
    }

    /**
     * @return array{DeviceCode, ?int}|null
     */
    #[Override]
    public function pollDevice(string $deviceHash, int $now): ?array
    {
        $entry = $this->devices[$deviceHash] ?? null;
        if ($entry === null) {
            return null;
        }
        $this->devices[$deviceHash]['polled'] = $now;

        return [$entry['code'], $entry['polled']];
    }

    #[Override]
    public function slowDevice(string $deviceHash): void
    {
        $code = $this->devices[$deviceHash]['code'] ?? null;
        if ($code !== null) {
            $this->devices[$deviceHash]['code'] = new DeviceCode(
                $code->client,
                $code->scope,
                $code->resource,
                $code->deviceIp,
                $code->createdAt,
                $code->expiresAt,
                $code->interval + 5,
                $code->status,
                $code->subject,
                $code->data,
            );
        }
    }

    #[Override]
    public function takeDevice(string $deviceHash): bool
    {
        $approved = ($this->devices[$deviceHash]['code'] ?? null)?->status === DeviceCode::APPROVED;
        if ($approved) {
            unset($this->devices[$deviceHash]);
        }

        return $approved;
    }

    /**
     * The device code hash of the pending, unexpired request with this user code hash.
     *
     * @psalm-impure
     */
    private function pending(string $userCodeHash): ?string
    {
        $hash = $this->userCodes[$userCodeHash] ?? '';
        $code = $this->devices[$hash]['code'] ?? null;

        return $code?->status === DeviceCode::PENDING && $code->expiresAt > time() ? $hash : null;
    }
}
