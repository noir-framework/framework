<?php

declare(strict_types=1);

namespace Noirapi\Lib\Session;

use Noirapi\Lib\Db\SqliteSetup;
use Override;
use PDO;

class SQLiteSessionHandler extends AbstractSessionHandler
{
    // Opened on first use: Kernel::boot() builds the handler on every request,
    // including those that never start a session.
    //phpcs:disable
    private PDO $pdo {
        get => $this->pdo ??= $this->connect();
    }
    //phpcs:enable

    /**
     * @param array<array-key, mixed> $pragmas the session config's `pragmas` (SqliteSetup::pragmas())
     * @psalm-mutation-free
     */
    public function __construct(private readonly string $path, private readonly array $pragmas = [])
    {
    }

    /** @noinspection SqlNoDataSourceInspection */
    private function connect(): PDO
    {
        $pdo = new PDO('sqlite:' . $this->path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
        ]);
        SqliteSetup::pragmas($pdo, $this->pragmas);
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS sessions (
                id TEXT PRIMARY KEY,
                data BLOB NOT NULL,
                last_activity INTEGER NOT NULL
            )'
        );

        return $pdo;
    }

    /**
     * @param string $id
     * @return string|null
     * @noinspection SqlResolve
     * @noinspection SqlNoDataSourceInspection
     */
    #[Override]
    protected function doRead(string $id): ?string
    {
        $stmt = $this->pdo->prepare('SELECT data, last_activity FROM sessions WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        // End the read: an open SELECT holds its snapshot, and the DELETE below can't upgrade a snapshot that another
        // connection has written past. SQLite then answers "database is locked" at once, whatever busy_timeout says.
        $stmt->closeCursor();

        if (! $row) {
            return null;
        }

        $maxLifetime = (int)ini_get('session.gc_maxlifetime');
        if ($row->last_activity < time() - $maxLifetime) {
            $this->doDestroy($id);

            return null;
        }

        return (string)$row->data;
    }

    /**
     * @param string $id
     * @param string $data
     * @return bool
     * @noinspection SqlResolve
     * @noinspection SqlNoDataSourceInspection
     * @noinspection SqlIdentifier
     */
    #[Override]
    protected function doWrite(string $id, string $data): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT OR REPLACE INTO sessions (id, data, last_activity) VALUES (?, ?, ?)'
        );

        return $stmt->execute([$id, $data, time()]);
    }

    /**
     * @noinspection SqlResolve
     * @noinspection SqlNoDataSourceInspection
     */
    #[Override]
    protected function doUpdate(string $id, string $data): bool
    {
        return $this->pdo->prepare('UPDATE sessions SET data = ?, last_activity = ? WHERE id = ?')
            ->execute([$data, time(), $id]);
    }

    /**
     * @param string $id
     * @return bool
     * @noinspection SqlResolve
     * @noinspection SqlNoDataSourceInspection
     */
    #[Override]
    protected function doDestroy(string $id): bool
    {
        return $this->pdo->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
    }

    /**
     * @param int $maxLifetime
     * @return int|false
     * @noinspection SqlResolve
     * @noinspection SqlNoDataSourceInspection
     */
    #[Override]
    protected function doGc(int $maxLifetime): int|false
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE last_activity < ?');
        $stmt->execute([time() - $maxLifetime]);

        return $stmt->rowCount();
    }
}
