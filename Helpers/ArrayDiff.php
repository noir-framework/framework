<?php

declare(strict_types=1);

namespace Noirapi\Helpers;

/**
 * The comparison behind Utils::array_diff_recursive().
 *
 * @internal
 */
final class ArrayDiff
{
    /**
     * @param array $left
     * @param array $right
     *
     * @return array what $left has that $right lacks or has with another value
     *
     * @psalm-pure
     */
    public static function recursive(array $left, array $right): array
    {
        $diff = [];

        foreach ($left as $k => $v) {
            if (! array_key_exists($k, $right)) {
                $diff[$k] = $v;
            } elseif (is_array($v) && is_array($right[$k])) {
                $rad = self::recursive($v, $right[$k]);
                if ($rad !== []) {
                    $diff[$k] = $rad;
                }
            } elseif (! self::same($v, $right[$k])) {
                $diff[$k] = $v;
            }
        }

        return $diff;
    }

    /**
     * @noinspection TypeUnsafeComparisonInspection
     *
     * @psalm-pure
     */
    private static function same(mixed $left, mixed $right): bool
    {
        if (! is_scalar($left) || ! is_scalar($right) || (is_string($left) && is_string($right))) {
            // two objects count as the same when their values are
            return is_object($left) && is_object($right) ? $left == $right : $left === $right;
        }

        return $left == $right;
    }
}
