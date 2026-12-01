<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use JsonException;
use Noirapi\Database\SQL\Join;
use Noirapi\Lib\Model;
use Override;

/**
 * PdoStore's device flow requests (PdoStore::devices()), in table <prefix>devices (schema.mysql.sql), on the
 * PdoStore's connection. Times are UTC datetimes.
 */
final readonly class PdoDeviceStore implements DeviceStore
{
    /** Seconds an expired request is kept, to answer expired_token. */
    private const int EXPIRED_TTL = 3600;
    private const array COLUMNS = [
        'scope', 'resource', 'ip', 'created_at', 'expires_at', 'poll_interval', 'polled_at', 'status', 'user_id',
        'data',
    ];

    /**
     * @param string $table the device codes
     * @param string $clients PdoStore's apps (to read each request's app)
     *
     * @psalm-mutation-free
     */
    public function __construct(
        private Model $model,
        private Store $store,
        private string $table,
        private string $clients,
    ) {
    }

    /**
     * @throws JsonException
     */
    #[Override]
    public function addDevice(string $deviceHash, string $userCodeHash, DeviceCode $code): void
    {
        $this->model->db->from($this->table)
            ->where('expires_at')->lessThan(self::time(time() - self::EXPIRED_TTL))
            ->delete();
        $this->model->db->insert([
            'device_hash'    => $deviceHash,
            'user_code_hash' => $userCodeHash,
            'client_id'      => $code->client->id,
            'scope'          => $code->scope,
            'resource'       => $code->resource,
            'ip'             => $code->deviceIp,
            'created_at'     => self::time($code->createdAt),
            'expires_at'     => self::time($code->expiresAt),
            'poll_interval'  => $code->interval,
            'status'         => $code->status,
            'user_id'        => $code->subject === '' ? null : $code->subject,
            'data'           => self::encode($code->data),
        ])->into($this->table);
    }

    #[Override]
    public function pendingDevice(string $userCodeHash): ?DeviceCode
    {
        $row = $this->select('user_code_hash', $userCodeHash, true);

        return $row === null ? null : $this->deviceCode($row);
    }

    /**
     * @param array<array-key, mixed> $data
     * @throws JsonException
     */
    #[Override]
    public function approveDevice(string $userCodeHash, string $subject, string $scope, array $data): bool
    {
        return $this->decide($userCodeHash, [
            'status'  => DeviceCode::APPROVED,
            'user_id' => $subject,
            'scope'   => $scope,
            'data'    => self::encode($data),
        ]);
    }

    #[Override]
    public function denyDevice(string $userCodeHash): bool
    {
        return $this->decide($userCodeHash, ['status' => DeviceCode::DENIED]);
    }

    /**
     * Sets $values on the pending, unexpired request with this user code hash.
     *
     * @param array<string, mixed> $values
     */
    private function decide(string $userCodeHash, array $values): bool
    {
        return $this->model->db->update($this->table)
            ->where('user_code_hash')->is($userCodeHash)
            ->andWhere('status')->is(DeviceCode::PENDING)
            ->andWhere('expires_at')->greaterThan(self::time(time()))
            ->set($values) === 1;
    }

    /**
     * @return array{DeviceCode, ?int}|null
     */
    #[Override]
    public function pollDevice(string $deviceHash, int $now): ?array
    {
        $row = $this->select('device_hash', $deviceHash, false);
        $code = $row === null ? null : $this->deviceCode($row);
        if ($code === null) {
            return null;
        }
        $this->model->db->update($this->table)->where('device_hash')->is($deviceHash)->set([
            'polled_at' => self::time($now),
        ]);
        $polled = isset($row->polled_at) ? strtotime($row->polled_at . ' UTC') : false;

        return [$code, $polled === false ? null : $polled];
    }

    #[Override]
    public function slowDevice(string $deviceHash): void
    {
        $this->model->db->update($this->table)->where('device_hash')->is($deviceHash)->increment('poll_interval', 5);
    }

    #[Override]
    public function takeDevice(string $deviceHash): bool
    {
        return $this->model->db->from($this->table)
            ->where('device_hash')->is($deviceHash)
            ->andWhere('status')->is(DeviceCode::APPROVED)
            ->delete() === 1;
    }

    /**
     * The row whose $column is $value (only a pending, unexpired one when $pending), with its app's client_id as
     * `client`.
     */
    private function select(string $column, string $value, bool $pending): ?object
    {
        $table = $this->table;
        $clients = $this->clients;
        $query = $this->model->db->from($table)
            ->leftJoin($clients, static function (Join $join) use ($table, $clients): void {
                $join->on($table . '.client_id', $clients . '.id');
            })
            ->where($table . '.' . $column)->is($value);
        if ($pending) {
            $query->andWhere($table . '.status')->is(DeviceCode::PENDING)
                ->andWhere($table . '.expires_at')->greaterThan(self::time(time()));
        }
        $columns = [$clients . '.client_id' => 'client'];
        foreach (self::COLUMNS as $name) {
            $columns[$table . '.' . $name] = $name;
        }
        $row = $query->select($columns)->fetchObject()->first();

        return is_object($row) ? $row : null;
    }

    /** A row as a DeviceCode, or null when its app is gone. */
    private function deviceCode(object $row): ?DeviceCode
    {
        $client = $this->store->client((string) ($row->client ?? ''));
        if ($client === null) {
            return null;
        }
        /** @var mixed $data */
        $data = json_decode((string) ($row->data ?? ''), true);

        return new DeviceCode(
            $client,
            (string) ($row->scope ?? ''),
            (string) ($row->resource ?? ''),
            (string) ($row->ip ?? ''),
            (int) strtotime(($row->created_at ?? '') . ' UTC'),
            (int) strtotime(($row->expires_at ?? '') . ' UTC'),
            (int) ($row->poll_interval ?? DeviceAuthorization::INTERVAL),
            (string) ($row->status ?? DeviceCode::PENDING),
            (string) ($row->user_id ?? ''),
            is_array($data) ? $data : [],
        );
    }

    /**
     * The data column: null for none.
     *
     * @param array<array-key, mixed> $data
     * @throws JsonException
     *
     * @psalm-pure
     */
    private static function encode(array $data): ?string
    {
        return $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @psalm-pure */
    private static function time(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }
}
