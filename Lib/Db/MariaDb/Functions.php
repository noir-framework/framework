<?php

declare(strict_types=1);

namespace Noirapi\Lib\Db\MariaDb;

use Pdo\Sqlite;

/**
 * Registers MariaDB's functions on a SQLite connection (docs/sqlite-mariadb.md), each for exactly the argument
 * counts MariaDB accepts, deterministic ones flagged so SQLite may use them in indexes and CHECKs.
 *
 * The JSON functions go under their private names (`MARIADB_JSON_EXTRACT`), which the rewriter calls, and under
 * their own names only where SQLite has no built-in function of that name: SQLite's json_extract(), json_valid(), ...
 * stay SQLite's for SQL that is not rewritten (execNative(), stored triggers, CHECKs and indexes), while a stored
 * schema naming JSON_VALUE() still opens. The other functions (LOWER, LENGTH, LIKE, ...) replace SQLite's on the
 * whole connection, so hand-written SQL gets MariaDB's Unicode-aware answers too.
 *
 * @psalm-api
 */
final class Functions
{
    /**
     * @param array<string, true> $builtIns SQLite's own function names, lower case (PRAGMA function_list)
     * @psalm-impure
     */
    public static function register(Sqlite $pdo, array $builtIns = []): void
    {
        foreach (FunctionSets::functions() as $name => [$callback, $counts, $deterministic]) {
            foreach (self::names($name, $builtIns) as $registered) {
                foreach ($counts as $count) {
                    $pdo->createFunction($registered, $callback, $count, $deterministic ? Sqlite::DETERMINISTIC : 0);
                }
            }
        }
        foreach (FunctionSets::aggregates() as $name => [$step, $finalize, $count]) {
            $pdo->createAggregate($name, $step, $finalize, $count);
        }
    }

    /**
     * The names a function is registered under.
     *
     * @param array<string, true> $builtIns
     * @return list<string>
     * @psalm-pure
     */
    public static function names(string $name, array $builtIns): array
    {
        if (! in_array($name, JsonWords::FUNCTIONS, true)) {
            return [$name];
        }
        $private = JsonWords::PRIVATE_PREFIX . $name;

        return isset($builtIns[strtolower($name)]) ? [$private] : [$private, $name];
    }
}
