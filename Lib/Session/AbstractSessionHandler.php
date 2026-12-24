<?php

declare(strict_types=1);

namespace Noirapi\Lib\Session;

use Override;
use RuntimeException;
use SessionHandlerInterface;
use SessionIdInterface;
use SessionUpdateTimestampHandlerInterface;

/** @psalm-api */
abstract class AbstractSessionHandler implements
    SessionHandlerInterface,
    SessionIdInterface,
    SessionUpdateTimestampHandlerInterface
{
    /** Set when a session cookie arrives but the backing session was missing or expired. */
    private static bool $staleSession = false;

    /** @var array{string, string}|null the session validateId() has just read, for the read() that follows it */
    private ?array $validated = null;

    /** The ID read() found stored. If it is gone when this request ends, someone signed out meanwhile. */
    private ?string $stored = null;

    /**
     * @noinspection PhpUnused
     */
    public static function wasStale(): bool
    {
        return self::$staleSession;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function open(string $path, string $name): bool
    {
        return true;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function close(): bool
    {
        return true;
    }

    #[Override]
    public function read(string $id): string|false
    {
        $data = $this->validated !== null && $this->validated[0] === $id ? $this->validated[1] : $this->doRead($id);
        $this->validated = null;
        $this->stored = $data === null ? null : $id;

        if ($data === null && isset($_COOKIE[session_name()])) {
            // Cookie arrived but session is gone or expired — potential stolen/stale cookie.
            self::$staleSession = true;
        }

        return $data ?? '';
    }

    /**
     * A new session ID, the one PHP would make itself. PHP 8.6 deprecates handlers without this method and PHP 9
     * requires it.
     *
     * @SuppressWarnings("PHPMD.CamelCaseMethodName") name fixed by SessionIdInterface.
     */
    #[Override]
    public function create_sid(): string //phpcs:ignore
    {
        $id = session_create_id();

        return is_string($id) && $id !== '' ? $id : throw new RuntimeException('PHP could not create a session ID');
    }

    /**
     * Whether the session exists. PHP asks this only of handlers that implement the interface: without it,
     * session.use_strict_mode does nothing and any ID a visitor sends is adopted.
     */
    #[Override]
    public function validateId(string $id): bool
    {
        $data = $this->doRead($id);
        $this->validated = $data === null ? null : [$id, $data];

        return $data !== null;
    }

    /**
     * Called instead of write() when the data did not change (session.lazy_write): the session was still used.
     */
    #[Override]
    public function updateTimestamp(string $id, string $data): bool
    {
        return $this->write($id, $data);
    }

    #[Override]
    public function write(string $id, string $data): bool
    {
        $this->validated = null;

        // writing it as new would bring back a session that was ended while this request ran
        return $this->stored === $id ? $this->doUpdate($id, $data) : $this->doWrite($id, $data);
    }

    #[Override]
    public function destroy(string $id): bool
    {
        $this->validated = null;

        return $this->doDestroy($id);
    }

    /**
     * @SuppressWarnings("PHPMD.ShortMethodName") name fixed by SessionHandlerInterface.
     */
    #[Override]
    public function gc(int $max_lifetime): int|false
    {
        return $this->doGc($max_lifetime);
    }

    /** @psalm-impure */
    abstract protected function doRead(string $id): ?string;

    /** @psalm-impure */
    abstract protected function doWrite(string $id, string $data): bool;

    /**
     * doWrite() for a session that was stored when this request began: it must not come back when it is gone. A handler
     * whose store can do that in one step overrides it. A session that is gone is no failure.
     *
     * @psalm-impure
     */
    protected function doUpdate(string $id, string $data): bool
    {
        return $this->doRead($id) === null || $this->doWrite($id, $data);
    }

    /** @psalm-impure */
    abstract protected function doDestroy(string $id): bool;

    /** @psalm-impure */
    abstract protected function doGc(int $maxLifetime): int|false;
}
