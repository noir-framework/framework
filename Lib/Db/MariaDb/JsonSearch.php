<?php

declare(strict_types=1);

namespace Noirapi\Lib\Db\MariaDb;

/**
 * The values at a path's steps (Json::path()) in a JSON document.
 *
 * @psalm-api
 */
final class JsonSearch
{
    /**
     * The values at a path.
     *
     * @param list<string|int> $steps
     * @return list<JsonNode>
     */
    public static function find(JsonNode $node, array $steps): array
    {
        return array_column(self::locate($node, $steps), 1);
    }

    /**
     * The values at several paths in the order they stand in the document, as MariaDB lists them, one two paths lead
     * to twice.
     *
     * @param list<list<string|int>> $paths
     * @return list<JsonNode>
     */
    public static function findAll(JsonNode $node, array $paths): array
    {
        $found = [];
        foreach ($paths as $steps) {
            array_push($found, ...self::locate($node, $steps));
        }
        usort($found, static function (array $first, array $second): int {
            foreach ($first[0] as $depth => $position) {
                $order = $position <=> ($second[0][$depth] ?? -1);
                if ($order !== 0) {
                    return $order;
                }
            }

            return count($first[0]) <=> count($second[0]);
        });

        return array_column($found, 1);
    }

    /**
     * The values at a path, each with where it stands: its position in the document, in the value there, …. [0] of
     * anything but an array is the value itself.
     *
     * @param list<string|int> $steps
     * @param list<int> $place
     * @return list<array{list<int>, JsonNode}>
     */
    private static function locate(JsonNode $node, array $steps, array $place = []): array
    {
        if ($steps === []) {
            return [[$place, $node]];
        }
        $step = array_shift($steps);
        if ($step === 0 && $node->type !== JsonNode::ARRAY) {
            return self::locate($node, $steps, $place);
        }
        $children = match (true) {
            $node->type === JsonNode::OBJECT && is_string($step) => array_map(
                static fn (array $member): JsonNode => $member[2],
                array_filter($node->members, static fn (array $member): bool => $step === '*' || $member[1] === $step),
            ),
            $node->type === JsonNode::ARRAY && is_int($step) => $step === -1
                ? $node->items
                : array_filter([$step => $node->items[$step] ?? null]),
            default => [],
        };
        $found = [];
        foreach ($children as $position => $child) {
            array_push($found, ...self::locate($child, $steps, [...$place, $position]));
        }

        return $found;
    }
}
