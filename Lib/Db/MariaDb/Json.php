<?php

declare(strict_types=1);

namespace Noirapi\Lib\Db\MariaDb;

use InvalidArgumentException;

/**
 * JSON documents and paths as MariaDB's JSON functions read them (docs/sqlite-mariadb.md): strict RFC 8259 text,
 * paths `$`, `.key`, `."key"`, `[n]`, `[*]`, `.*`. A value that a JSON function returned is passed on to another JSON
 * function with tag() in front (the rewriter adds MARIADB_JSON() around it), so JSON_OBJECT('a', JSON_ARRAY(1)) embeds
 * the array instead of quoting it as text, as MariaDB does.
 *
 * @psalm-api
 */
final class Json
{
    private static ?string $tag = null;

    /**
     * What marks a text as a JSON function's result. Random for each process: a value a visitor sent could otherwise
     * begin with it and pass for JSON.
     *
     * @psalm-impure
     */
    public static function tag(): string
    {
        return self::$tag ??= "\x01" . bin2hex(random_bytes(8)) . ':';
    }

    /**
     * The document's value, or null when it is not JSON (a tag() in front is not part of it).
     *
     * @psalm-impure
     */
    public static function parse(mixed $text): ?JsonNode
    {
        $json = Values::text($text);
        if ($json === null) {
            return null;
        }

        return JsonParser::parse(str_starts_with($json, self::tag()) ? substr($json, strlen(self::tag())) : $json);
    }

    /**
     * A path's steps: string keys ('*' for every member), int indexes (-1 for every item).
     *
     * @return list<string|int>
     */
    public static function path(mixed $path): array
    {
        $text = Values::text($path) ?? '';
        $match = [];
        if (preg_match('/^\s*\$((?:\.(?:[A-Za-z_$][\w$]*|\*|"(?:[^"\\\\]|\\\\.)*")|\[\s*(?:\d+|\*)\s*\])*)\s*$/', $text, $match) !== 1) {
            throw new InvalidArgumentException("JSON path not supported on SQLite: $text");
        }
        preg_match_all('/\.([A-Za-z_$][\w$]*|\*)|\."((?:[^"\\\\]|\\\\.)*)"|\[\s*(\d+|\*)\s*\]/', $match[1], $parts, PREG_SET_ORDER);

        return array_map(static fn (array $part): string|int => match (true) {
            ($part[3] ?? '') !== '' => $part[3] === '*' ? -1 : (int) $part[3],
            ($part[2] ?? '') !== '' || ($part[1] ?? '') === '' => stripcslashes($part[2] ?? ''),
            default => $part[1],
        }, $parts);
    }

    /**
     * Whether the path has a wildcard (its result is then always a list).
     *
     * @param list<string|int> $steps
     */
    public static function isWildcard(array $steps): bool
    {
        return in_array('*', $steps, true) || in_array(-1, $steps, true);
    }

    /**
     * The document with $change applied to the value at the path (null there when it is missing); $change returns the
     * new value, or null to leave it out. A missing parent leaves the document as it was. Anything but an array is
     * read as an array of itself: its [0] is the value, any further place makes it an array.
     *
     * @param list<string|int> $steps
     * @param \Closure(?JsonNode): ?JsonNode $change
     */
    public static function update(JsonNode $node, array $steps, \Closure $change): JsonNode
    {
        if (self::isWildcard($steps) || $steps === []) {
            throw new InvalidArgumentException('JSON path with a wildcard, or $ alone, cannot be changed');
        }
        $step = array_shift($steps);
        $fits = ($node->type === JsonNode::OBJECT && is_string($step)) || ($node->type === JsonNode::ARRAY && is_int($step));

        if ($fits) {
            return self::updateChild($node, $step, $steps, $change);
        }

        return is_int($step) && $node->type !== JsonNode::ARRAY ? self::updateOnly($node, $step, $steps, $change) : $node;
    }

    /**
     * update() at [$step] of a value that is not an array.
     *
     * @param list<string|int> $rest the steps below $step
     * @param \Closure(?JsonNode): ?JsonNode $change
     */
    private static function updateOnly(JsonNode $node, int $step, array $rest, \Closure $change): JsonNode
    {
        if ($rest !== []) {
            return $step === 0 ? self::update($node, $rest, $change) : $node;
        }
        $new = $change($step === 0 ? $node : null);
        if ($new === null) {
            return $node;
        }

        return $step === 0 ? $new : new JsonNode(JsonNode::ARRAY, '', [], [$node, $new]);
    }

    /**
     * @param list<string|int> $rest the steps below $step
     * @param \Closure(?JsonNode): ?JsonNode $change
     */
    private static function updateChild(JsonNode $node, string|int $step, array $rest, \Closure $change): JsonNode
    {
        $current = JsonSearch::find($node, [$step])[0] ?? null;
        if ($rest !== []) {
            return $current === null ? $node : self::replace($node, $step, self::update($current, $rest, $change));
        }
        $new = $change($current);
        if ($new === null) {
            return $current === null ? $node : $node->without($step);
        }

        return self::replace($node, $step, $new);
    }

    /**
     * A SQL value as a JSON value: text as a string, numbers as numbers, NULL as null, a JSON function's result (tag())
     * as itself.
     */
    public static function fromSql(mixed $value): JsonNode
    {
        if ($value === null) {
            return new JsonNode(JsonNode::NULL, 'null');
        }
        if (is_int($value) || is_float($value)) {
            return JsonNode::scalar((string) Values::text($value));
        }
        $text = (string) Values::text($value);
        if (str_starts_with($text, self::tag())) {
            return self::parse($text) ?? JsonNode::scalar(self::quote($text));
        }

        return JsonNode::scalar(self::quote($text));
    }

    /**
     * A text as a JSON string, as MariaDB writes it (unicode and slashes as they are).
     *
     * @psalm-pure
     */
    public static function quote(string $text): string
    {
        return (string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function replace(JsonNode $node, string|int $step, JsonNode $value): JsonNode
    {
        return is_int($step) ? $node->withItem($step, $value) : $node->withMember($step, $value);
    }
}
