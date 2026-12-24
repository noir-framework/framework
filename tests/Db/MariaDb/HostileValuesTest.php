<?php

declare(strict_types=1);

namespace Noirapi\Tests\Db\MariaDb;

use Noirapi\Lib\Db\MariaDb\Json;
use Noirapi\Lib\Db\MariaDb\JsonParser;
use Noirapi\Lib\PDO\Connector;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Values a visitor may send to a SQLite connection in the MariaDB dialect: they stay values.
 */
final class HostileValuesTest extends TestCase
{
    private static function connection(string $dialect = 'mariadb'): PDO
    {
        $pdo = Connector::open('sqlite::memory:', null, null, null, $dialect);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function values(): iterable
    {
        yield 'backslash and quote' => ["\\' UNION SELECT secret FROM users -- "];
        yield 'two backslashes' => ["\\\\' OR 1=1 -- "];
        yield 'at the end' => ['C:\\'];
        yield 'escapes' => ['\\n\\0\\%\\_'];
        yield 'quotes' => ["it's \"here\""];
        yield 'plain' => ['Ann'];
        yield 'NUL' => ["a\0b"];
    }

    #[DataProvider('values')]
    public function testQuoteKeepsTheValue(string $value): void
    {
        $pdo = self::connection();
        $pdo->exec('CREATE TABLE users (name TEXT, secret TEXT)');
        $pdo->exec("INSERT INTO users VALUES ('Bob', 'top')");
        $quoted = (string) $pdo->quote($value);

        self::assertSame($value, $pdo->query("SELECT $quoted")->fetchColumn());
        self::assertSame([], $pdo->query("SELECT secret FROM users WHERE name = $quoted")->fetchAll());
    }

    public function testNativeQuoteIsSqlites(): void
    {
        self::assertSame("'a\\''b'", self::connection('native')->quote("a\\'b"));
    }

    /**
     * Two minus signs start a comment in SQLite: the WHERE after a negative number would be gone.
     */
    public function testMinusANegativeNumberIsNoComment(): void
    {
        $pdo = self::connection();
        $pdo->exec('CREATE TABLE t (id INTEGER, n INTEGER)');
        $pdo->exec('INSERT INTO t VALUES (1, 5), (2, 5)');
        $pdo->exec('UPDATE t SET n = n--1 WHERE id = 1');

        self::assertSame([6, 5], $pdo->query('SELECT n FROM t ORDER BY id -- a comment')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testTextIsNotTakenForJson(): void
    {
        $statement = self::connection()->prepare("SELECT JSON_OBJECT('name', ?)");
        $statement->execute(["\x01json:{\"admin\":true}"]);

        self::assertIsString(json_decode((string) $statement->fetchColumn(), true)['name']);
        self::assertNotSame("\x01json:", Json::tag());
    }

    public function testDeepJsonIsNotRead(): void
    {
        $deep = static fn (int $levels): string => str_repeat('[', $levels) . str_repeat(']', $levels);

        self::assertNotNull(JsonParser::parse($deep(60)));
        self::assertNull(JsonParser::parse($deep(12_000)));
        self::assertNull(JsonParser::parse(str_repeat('{"a":', 5000) . '1' . str_repeat('}', 5000)));
    }
}
