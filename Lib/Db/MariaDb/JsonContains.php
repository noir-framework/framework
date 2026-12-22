<?php

declare(strict_types=1);

namespace Noirapi\Lib\Db\MariaDb;

/**
 * JSON_CONTAINS() and JSON_CONTAINS_PATH() as MariaDB answers them: an array contains each of the candidate's items,
 * an object each of its members, a scalar equals (numbers by value).
 *
 * @psalm-api
 */
final class JsonContains
{
    /**
     * JSON_CONTAINS(doc, candidate[, path]): MariaDB's containment (an array contains each of the candidate's items,
     * an object each of its members, a scalar equals).
     */
    public static function contains(mixed $document, mixed $candidate, mixed $path = '$'): ?int
    {
        $wanted = Json::parse($candidate);
        if ($wanted === null || Json::parse($document) === null) {
            return null;
        }
        $node = JsonFunctions::valueAt($document, $path);

        // nothing at the path is 0, not NULL
        return $node !== null && self::holds($node, $wanted) ? 1 : 0;
    }

    public static function containsPath(mixed $document, mixed $mode, mixed ...$paths): ?int
    {
        $node = Json::parse($document);
        $all = strtolower((string) Values::text($mode)) === 'all';
        if ($node === null || $paths === []) {
            return null;
        }
        $hits = array_map(static fn (mixed $path): bool => JsonSearch::find($node, Json::path($path)) !== [], $paths);

        return ($all ? ! in_array(false, $hits, true) : in_array(true, $hits, true)) ? 1 : 0;
    }

    private static function holds(JsonNode $target, JsonNode $wanted): bool
    {
        if ($target->type === JsonNode::ARRAY) {
            return $wanted->type === JsonNode::ARRAY
                ? array_all($wanted->items, static fn (JsonNode $item): bool => self::holds($target, $item))
                : array_any($target->items, static fn (JsonNode $have): bool => self::holds($have, $wanted));
        }
        if ($target->type === JsonNode::OBJECT) {
            return $wanted->type === JsonNode::OBJECT && self::holdsMembers($target, $wanted);
        }

        return self::same($target, $wanted);
    }

    private static function holdsMembers(JsonNode $target, JsonNode $wanted): bool
    {
        return array_all($wanted->members, static function (array $member) use ($target): bool {
            $have = JsonSearch::find($target, [$member[1]])[0] ?? null;

            return $have !== null && self::holds($have, $member[2]);
        });
    }

    /**
     * Two scalars: 1 is 1.0, but the text "1" is not the number 1.
     */
    private static function same(JsonNode $target, JsonNode $wanted): bool
    {
        $numbers = [JsonNode::INTEGER, JsonNode::DOUBLE];
        if (in_array($target->type, $numbers, true) && in_array($wanted->type, $numbers, true)) {
            return $target->raw === $wanted->raw || (float) $target->raw === (float) $wanted->raw;
        }

        return $target->type === $wanted->type && $target->text() === $wanted->text();
    }
}
