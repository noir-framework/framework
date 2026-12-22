<?php

declare(strict_types=1);

namespace Noirapi\Lib\Tracy;

use Stringable;

/**
 * Text for the panels' HTML. What they show comes from requests, databases and other servers.
 */
final class Html
{
    /**
     * $value escaped for text and for quoted attributes; arrays and other objects as print_r() shows them.
     */
    public static function escape(mixed $value): string
    {
        $text = $value === null || is_scalar($value) || $value instanceof Stringable
            ? (string) $value
            : print_r($value, true);

        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
