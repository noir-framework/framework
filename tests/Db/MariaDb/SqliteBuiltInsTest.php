<?php

declare(strict_types=1);

namespace Noirapi\Tests\Db\MariaDb;

use Noirapi\Lib\Db\MariaDb\FunctionSets;
use Noirapi\Lib\Db\MariaDb\Functions;
use Noirapi\Lib\Db\MariaDb\JsonWords;
use Noirapi\Lib\Db\MariaDb\Rewriter;
use Noirapi\Lib\PDO\Connector;
use Noirapi\Lib\PDO\Sqlite;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * MariaDB's JSON functions live under private names on SQLite, so SQL that is not rewritten (execNative(), stored
 * triggers, CHECKs, indexes) keeps SQLite's own json_extract(), json_valid(), ...
 */
final class SqliteBuiltInsTest extends TestCase
{
    private const string DOC = '{"id":"ab"}';

    private static function pdo(): Sqlite
    {
        $pdo = Connector::open('sqlite::memory:', null, null, null, Connector::DIALECT_MARIADB);
        self::assertInstanceOf(Sqlite::class, $pdo);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    public function testRewrittenSqlGetsMariaDbsAnswer(): void
    {
        $pdo = self::pdo();

        self::assertSame('"ab"', $pdo->query("SELECT json_extract('" . self::DOC . "', '$.id')")->fetchColumn());
        self::assertSame('{"n": [1, 2]}', $pdo->query("SELECT JSON_OBJECT('n', JSON_ARRAY(1, 2))")->fetchColumn());
    }

    public function testNativeSqlGetsSqlitesOwnFunctions(): void
    {
        $pdo = self::pdo();
        $pdo->execNative(
            'CREATE TABLE remote (doc TEXT CHECK (json_valid(doc))); CREATE TABLE seen (id TEXT);'
            . " CREATE TRIGGER copy AFTER INSERT ON remote BEGIN INSERT INTO seen VALUES (json_extract(NEW.doc, '$.id')); END;"
        );

        $pdo->exec("INSERT INTO remote VALUES ('" . self::DOC . "')");

        self::assertSame('ab', $pdo->query('SELECT id FROM seen')->fetchColumn(), 'the trigger runs SQLite\'s json_extract');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM remote WHERE json_extract(doc, ?) = ?');
        $stmt->execute(['$.id', '"ab"']);
        self::assertSame(1, $stmt->fetchColumn(), 'a query written for MariaDB still gets MariaDB\'s answer');
    }

    public function testCallsGoToThePrivateNames(): void
    {
        self::assertSame(
            "SELECT MARIADB_JSON_OBJECT('n', MARIADB_JSON(MARIADB_JSON_ARRAY(1))), MARIADB_JSON_VALUE(a, '$.x') FROM t",
            Rewriter::rewrite("SELECT JSON_OBJECT('n', json_array(1)), JSON_VALUE(a, '$.x') FROM t"),
        );
        self::assertSame('SELECT json_type FROM t', Rewriter::rewrite('SELECT json_type FROM t'), 'a column keeps its name');
    }

    public function testBareNamesOnlyWhereSqliteHasNone(): void
    {
        $builtIns = ['json_extract' => true];

        self::assertSame(['MARIADB_JSON_EXTRACT'], Functions::names('JSON_EXTRACT', $builtIns));
        self::assertSame(['MARIADB_JSON_VALUE', 'JSON_VALUE'], Functions::names('JSON_VALUE', $builtIns));
        self::assertSame(['LOWER'], Functions::names('LOWER', $builtIns), 'the other functions keep their names');

        // a schema stored before the private names still works: JSON_VALUE() has no SQLite built-in
        $pdo = self::pdo();
        $pdo->execNative("CREATE VIEW old AS SELECT JSON_VALUE('" . self::DOC . "', '$.id') AS id");
        self::assertSame('ab', $pdo->query('SELECT id FROM old')->fetchColumn());
    }

    public function testEveryJsonFunctionIsListed(): void
    {
        $json = array_values(array_filter(
            array_keys(FunctionSets::functions()),
            static fn (string $name): bool => str_starts_with($name, 'JSON_'),
        ));
        sort($json);
        $listed = JsonWords::FUNCTIONS;
        sort($listed);

        self::assertSame($json, $listed);
    }
}
