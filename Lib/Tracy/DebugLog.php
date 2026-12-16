<?php

declare(strict_types=1);

namespace Noirapi\Lib\Tracy;

/**
 * What the PDO and Curl panels of Tracy's bar collect: every query and every HTTP request, kept in memory until the
 * panel shows them at the end of a request. The bar shows only in Tracy's development mode, so Kernel::boot() turns
 * collecting off in every other mode; and a log never holds more than twice $limit entries, so a process that runs
 * for days (a CLI daemon, a worker, a persistent runtime) cannot fill its memory with them, even in development.
 *
 * @psalm-api
 */
final class DebugLog
{
    /** Whether the panels' logs are kept at all: Kernel::boot() sets it to Tracy's development mode. */
    public static bool $enabled = true;

    /** The newest entries a log keeps: it is cut back to this many once it reaches twice as many. */
    public static int $limit = 1000;

    /**
     * Appends $entry to $log while collecting is on. A log that reaches twice $limit keeps only its newest $limit
     * entries, so the cut happens once every $limit entries rather than on each one.
     *
     * @template T
     * @param list<T> $log
     * @param T $entry
     * @param-out list<T> $log
     * @psalm-impure
     */
    public static function append(array &$log, mixed $entry): void
    {
        if (! self::$enabled) {
            return;
        }

        $log[] = $entry;

        $limit = max(1, self::$limit);
        if (count($log) >= 2 * $limit) {
            $log = array_slice($log, -$limit);
        }
    }
}
