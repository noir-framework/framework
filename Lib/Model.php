<?php

declare(strict_types=1);

namespace Noirapi\Lib;

use Nette\Utils\Paginator;
use Noirapi\Config;
use Noirapi\Helpers\Utils;
use Noirapi\Database\Connection;
use Noirapi\Database\Database;
use Noirapi\Lib\Db\MariaDb\Connection as MariaDbConnection;
use Noirapi\Lib\Db\SqliteSetup;
use Noirapi\Lib\PDO\Connector;
use Noirapi\Lib\PDO\LoggedPdo;
use Noirapi\Lib\PDO\Sqlite;
use RuntimeException;

/**
 * @psalm-consistent-constructor
 * @psalm-api
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") this is the base ORM query
 * builder every app model extends; each public method is a distinct query
 * operation (select/insert/update/delete/etc.) consumers rely on directly.
 */
class Model
{
    public string $driver;
    /**
     * Opened on first access, so constructing a model never touches the database
     * by itself. Uses the per-driver pooled connection; see connect().
     *
     * @SuppressWarnings("PHPMD.ShortVariable") public API every app model uses as $this->db.
     */
    //phpcs:disable
    public Database $db {
        get => $this->db ??= $this->openDatabase(false);
    }
    //phpcs:enable
    /** @var array<string, \PDO&LoggedPdo> */
    protected static array $pdo = [];
    private array $params;
    /** the key of this model's shared connection in $pdo: the driver, or driver#hash for parameters of its own */
    private readonly string $pool;

    /**
     * @param string|null $driver
     * @param array $params
     */
    public function __construct(?string $driver = null, array $params = [])
    {
        $drivers = Config::get('db');
        if ($driver === null) {
            $this->driver = array_key_first($drivers);
        } else {
            $this->driver = $driver;
        }

        if (empty($params)) {
            $this->params = $drivers[$this->driver];
        } else {
            $this->params = $params;
        }

        $this->pool = $this->params === ($drivers[$this->driver] ?? null)
            ? $this->driver
            : $this->driver . '#' . hash('xxh128', serialize($this->params));

        if (
            str_starts_with($this->driver, 'sqlite') && (! Utils::isAbsolutePath($this->params['dsn']) &&
                ! str_contains($this->params['dsn'], 'memory'))
        ) {
            $this->params['dsn'] = WritableRoot::get() . '/data/' . $this->params['dsn'];
        }
    }

    /**
     * @return static
     *
     * @noinspection PhpUnused
     */
    public static function getCachedInstance(): static
    {
        return new static();
    }

    /**
     * @return static
     */
    public static function getNewInstance(): static
    {
        $static = new static();
        $static->connect(true);

        return $static;
    }

    /**
     * Connects right away instead of on first use of $db. With $new = true it opens
     * a dedicated connection (e.g. to reconnect after the server went away);
     * otherwise it (re)attaches to the pooled one for this driver and these parameters.
     *
     * @param bool $new
     * @return void
     */
    public function connect(bool $new): void
    {
        $this->db = $this->openDatabase($new);
    }

    /**
     * @param bool $new
     * @return Database
     */
    private function openDatabase(bool $new): Database
    {
        if ($new) {
            $pdo = $this->newPdo();
            $idx = count(self::$pdo) + 1;
            self::$pdo["$this->driver:$idx"] = $pdo;
        } elseif (! isset(self::$pdo[$this->pool])) {
            $pdo = $this->newPdo();
            self::$pdo[$this->pool] = $pdo;
        } else {
            $pdo = self::$pdo[$this->pool];
        }

        // a SQLite connection in the MariaDB dialect gets the MySQL query compiler (docs/sqlite-mariadb.md)
        $connection = $pdo instanceof Sqlite && $pdo->isMariaDb()
            ? MariaDbConnection::fromPDO($pdo)
            : Connection::fromPDO($pdo);

        return new Database($connection);
    }

    /**
     * @return array<string, \PDO&LoggedPdo>
     */
    public static function tracyGetPdo(): array
    {
        return self::$pdo;
    }

    /**
     */
    public static function flushPdoCache(): void
    {
        self::$pdo = [];
    }

    /**
     * @return void
     *
     * @noinspection PhpUnused
     *
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function clear(): void
    {
        unset(self::$pdo[$this->pool]);
    }

    /**
     * @return string
     */
    public function lastId(): string
    {
        return $this->db->getConnection()->getPDO()->lastInsertId();
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function inTransaction(): bool
    {
        return $this->db->getConnection()->getPDO()->inTransaction();
    }

    /**
     * @return void
     * @noinspection PhpUnused
     */
    public function begin(): void
    {
        if ($this->driver === 'mysql') {
            $this->db->getConnection()->getPDO()->setAttribute(\PDO::ATTR_AUTOCOMMIT, 0);
        }

        $this->db->getConnection()->getPDO()->beginTransaction();
    }

    /**
     * @return void
     * @noinspection PhpUnused
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function commit(): void
    {
        $this->db->getConnection()->getPDO()->commit();

        if ($this->driver === 'mysql') {
            $this->db->getConnection()->getPDO()->setAttribute(\PDO::ATTR_AUTOCOMMIT, 1);
        }
    }

    /**
     * @noinspection PhpUnused
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function rollback(): void
    {
        $this->db->getConnection()->getPDO()->rollBack();

        if ($this->driver === 'mysql') {
            $this->db->getConnection()->getPDO()->setAttribute(\PDO::ATTR_AUTOCOMMIT, 1);
        }
    }

    /**
     * @param int $itemCount
     * @param int $itemsPerPage
     * @param int|null $page
     * @return Paginator
     * @noinspection PhpUnused
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function paginator(int $itemCount, int $itemsPerPage = 20, ?int $page = null): Paginator
    {
        if (! class_exists(Paginator::class)) {
            throw new RuntimeException('Unable to find nette/paginator');
        }

        $paginator = new Paginator();
        $paginator->setItemCount($itemCount);
        $paginator->setItemsPerPage($itemsPerPage);
        if ($page !== null) {
            $paginator->setPage($page);
        }

        return $paginator;
    }

    /**
     * @param string $table
     * @return void
     * @noinspection UnusedFunctionResultInspection
     * @noinspection PhpUnused
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function lock(string $table): void
    {
        $this->db->getConnection()->query("LOCK TABLES $table WRITE");
    }

    /**
     * @return void
     * @noinspection UnusedFunctionResultInspection
     * @noinspection PhpUnused
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function unlock(): void
    {
        $this->db->getConnection()->query('UNLOCK TABLES');
    }

    /**
     * Opens the driver's own connection class (Pdo\Mysql, Pdo\Sqlite, as PDO::connect() does) with query logging.
     * SQLite transactions begin IMMEDIATE (see Connector::open()); a SQLite connection then gets its config's pragmas
     * and pending migrations (SqliteSetup).
     *
     * @return \PDO&LoggedPdo
     */
    private function newPdo(): \PDO
    {
        $pdo = Connector::open(
            $this->driver . ':' . $this->params['dsn'],
            $this->params['user'] ?? null,
            $this->params['pass'] ?? null,
            null,
            (string) ($this->params['dialect'] ?? Connector::DIALECT_NATIVE),
        );
        $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, false);
        $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        if (str_starts_with($this->driver, 'sqlite')) {
            SqliteSetup::configure($pdo, $this->params);
        }

        return $pdo;
    }
}
