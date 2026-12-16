<?php

declare(strict_types=1);

namespace Noirapi\Tests\Tracy;

use Noirapi\Lib\PDO\PDO;
use Noirapi\Lib\Tracy\DebugLog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The Tracy panels' logs stay bounded: nothing is kept while DebugLog is off (outside development mode), and at most
 * twice DebugLog::$limit entries, the newest, while it is on. A process that runs for days would otherwise keep every
 * query it ever ran (about 700 bytes each).
 */
#[CoversClass(DebugLog::class)]
#[CoversClass(PDO::class)]
final class DebugLogTest extends TestCase
{
    protected function setUp(): void
    {
        DebugLog::$enabled = true;
        DebugLog::$limit = 1000;
    }

    protected function tearDown(): void
    {
        DebugLog::$enabled = true;
        DebugLog::$limit = 1000;
    }

    public function testAppendKeepsEntriesWhileEnabled(): void
    {
        $log = [];
        DebugLog::append($log, 'a');
        DebugLog::append($log, 'b');

        self::assertSame(['a', 'b'], $log);
    }

    public function testAppendKeepsNothingWhileDisabled(): void
    {
        DebugLog::$enabled = false;
        $log = [];
        DebugLog::append($log, 'a');

        self::assertSame([], $log);
    }

    public function testTheLogKeepsTheNewestBelowTwiceLimit(): void
    {
        DebugLog::$limit = 3;
        $log = [];
        for ($i = 1; $i <= 100; $i++) {
            DebugLog::append($log, $i);
            self::assertLessThan(6, count($log));
        }

        self::assertSame(100, $log[array_key_last($log)]);
        self::assertSame(range(101 - count($log), 100), $log, 'the newest entries, in order, as a list');
    }

    public function testEveryKindOfQueryIsLoggedWhileEnabled(): void
    {
        $pdo = $this->pdo();
        $pdo->query('SELECT 1');
        $statement = $pdo->prepare('SELECT name FROM t WHERE id = ?');
        $statement->execute([1]);

        $log = json_encode($pdo->getLog(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('CREATE TABLE', $log, 'exec()');
        self::assertStringContainsString('SELECT 1', $log, 'query()');
        self::assertStringContainsString('WHERE id = 1', $log, 'a prepared statement, with its binding');
    }

    public function testNoQueryIsLoggedWhileDisabled(): void
    {
        $pdo = $this->pdo();
        $pdo->clearLog();
        DebugLog::$enabled = false;

        $pdo->exec("INSERT INTO t VALUES (2, 'b')");
        $pdo->query('SELECT 1');
        $statement = $pdo->prepare('SELECT name FROM t WHERE id = ?');
        $statement->execute([1]);

        self::assertSame([], $pdo->getLog());
    }

    public function testALongRunKeepsABoundedLog(): void
    {
        DebugLog::$limit = 50;
        $pdo = $this->pdo();
        $statement = $pdo->prepare('SELECT name FROM t WHERE id = ?');
        for ($i = 0; $i < 10_000; $i++) {
            $statement->execute([1]);
        }

        self::assertLessThan(100, count($pdo->getLog()));
    }

    public function testClearLogForgetsTheQueries(): void
    {
        $pdo = $this->pdo();
        self::assertNotSame([], $pdo->getLog());

        $pdo->clearLog();

        self::assertSame([], $pdo->getLog());
    }

    private function pdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE t (id INTEGER, name TEXT)');
        $pdo->exec("INSERT INTO t VALUES (1, 'a')");

        return $pdo;
    }
}
