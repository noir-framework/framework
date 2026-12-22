<?php

declare(strict_types=1);

namespace Noirapi\Lib\LatteLint;

use Latte\Compiler\Node;
use Latte\Compiler\Nodes\Php\Expression\VariableNode;
use Latte\Compiler\Nodes\Php\ListItemNode;
use Latte\Compiler\Nodes\Php\ListNode;

use function array_push;
use function is_string;

/**
 * What a loop or `{do $x = …}` assigns to: a variable, or each one in `[$id, 'name' => $name]`.
 */
final class AssignTarget
{
    /**
     * @return list<string> the variables' names
     * @psalm-mutation-free
     */
    public static function names(Node $target): array
    {
        if ($target instanceof VariableNode) {
            return is_string($target->name) ? [$target->name] : [];
        }

        $names = [];
        foreach ($target instanceof ListNode ? $target->items : [] as $item) {
            if ($item instanceof ListItemNode) {
                array_push($names, ...self::names($item->value));
            }
        }

        return $names;
    }
}
