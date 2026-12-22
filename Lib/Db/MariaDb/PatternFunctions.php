<?php

declare(strict_types=1);

namespace Noirapi\Lib\Db\MariaDb;

use InvalidArgumentException;
use RuntimeException;

/**
 * LIKE and REGEXP as MariaDB matches them, for SQLite (docs/sqlite-mariadb.md). SQLite runs `x LIKE p [ESCAPE e]` as
 * like(p, x[, e]) and `x REGEXP p` as regexp(p, x), so these replace them on the connection:
 * - LIKE is case- and accent-insensitive in every script (utf8mb4_general_ci; SQLite's folds ASCII only), and a
 *   backslash escapes % and _ unless ESCAPE says otherwise, as in MariaDB;
 * - REGEXP is a case-insensitive PCRE match anywhere in the text (MariaDB's REGEXP is PCRE too).
 *
 * @psalm-api
 */
final class PatternFunctions
{
    /**
     * SQL name => [callable, argument counts, deterministic]
     *
     * @return array<string, array{callable, list<int>, bool}>
     * @psalm-pure
     */
    public static function definitions(): array
    {
        return [
            'LIKE' => [self::like(...), [2, 3], true],
            'REGEXP' => [self::regexp(...), [2], true],
        ];
    }

    /** @psalm-impure */
    private static function like(mixed $pattern, mixed $value, mixed $escape = '\\'): ?int
    {
        $wanted = Values::text($pattern);
        $text = Values::text($value);
        if ($wanted === null || $text === null) {
            return null;
        }

        $parts = self::likeParts(Collation::fold($wanted), (string) $escape);

        return self::holdsParts(Collation::fold($text), $parts) ? 1 : 0;
    }

    /**
     * The text starts with the first part, ends with the last and has the others between them in order. Each part is
     * taken at its first place, as a later one can never match more; one regex for the whole pattern would try them
     * all and run into PCRE's limits on a long text.
     *
     * @param non-empty-list<string> $parts
     * @psalm-impure
     */
    private static function holdsParts(string $text, array $parts): bool
    {
        $position = 0;
        $final = count($parts) - 1;
        foreach ($parts as $index => $part) {
            $match = [];
            $regex = '/' . ($index === 0 ? '\\G' : '') . $part . ($index === $final ? '\\z' : '') . '/su';
            $found = preg_match($regex, $text, $match, PREG_OFFSET_CAPTURE, $position);
            if ($found === false) {
                // an engine error is not an answer: "no match" would silently leave rows out
                throw new RuntimeException('LIKE: ' . preg_last_error_msg());
            }
            if ($found === 0) {
                return false;
            }
            $position = $match[0][1] + strlen($match[0][0]);
        }

        return true;
    }

    /**
     * The regexes of a LIKE pattern's parts, split at %: _ is any one character, the escape takes the next literally.
     *
     * @return non-empty-list<string>
     * @psalm-pure
     */
    private static function likeParts(string $pattern, string $escape): array
    {
        $parts = [];
        $part = '';
        $chars = mb_str_split($pattern);
        $count = count($chars);
        for ($at = 0; $at < $count; $at++) {
            $char = $chars[$at];
            if ($char === $escape && $at + 1 < $count) {
                $part .= preg_quote($chars[++$at], '/');
            } elseif ($char === '%') {
                $parts[] = $part;
                $part = '';
            } else {
                $part .= $char === '_' ? '.' : preg_quote($char, '/');
            }
        }
        $parts[] = $part;

        return $parts;
    }

    /**
     * @psalm-impure
     */
    private static function regexp(mixed $pattern, mixed $value): ?int
    {
        $regex = Values::text($pattern);
        $text = Values::text($value);
        if ($regex === null || $text === null) {
            return null;
        }
        // \x01 as the delimiter: it cannot be in a pattern written in SQL text. An invalid pattern warns: that
        // becomes the error below, not a PHP warning
        set_error_handler(static fn (): bool => true);
        try {
            $result = preg_match("\x01" . $regex . "\x01iu", $text);
        } finally {
            restore_error_handler();
        }
        if ($result === false) {
            throw new InvalidArgumentException('REGEXP: not a valid regular expression: ' . $regex);
        }

        return $result;
    }
}
