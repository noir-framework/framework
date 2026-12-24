<?php

declare(strict_types=1);

namespace Noirapi\Lib\Db\MariaDb;

use RuntimeException;

/**
 * Strict RFC 8259 JSON text into JsonNode values that keep each scalar's text and each object's and array's text as
 * written (MariaDB's JSON_QUERY returns it unchanged).
 *
 * @psalm-api
 */
final class JsonParser
{
    /** Arrays and objects inside each other. Each level keeps its own text, so deeper ones would take all memory. */
    private const int MAX_DEPTH = 64;
    private const string NUMBER = '/\G-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][-+]?\d+)?/';
    /** What ends a run of plain characters in a string: its closing quote, an escape, or a control character. */
    private const string STOPS = "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f"
        . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f";

    /**
     * The value of a whole JSON text, or null when it is not one.
     */
    public static function parse(string $json): ?JsonNode
    {
        if (! mb_check_encoding($json, 'UTF-8')) {
            return null;
        }
        $pos = 0;
        $node = self::value($json, $pos);
        self::space($json, $pos);

        return $node !== null && $pos === strlen($json) ? $node : null;
    }

    private static function value(string $json, int &$pos, int $depth = 0): ?JsonNode
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        self::space($json, $pos);
        $char = $json[$pos] ?? '';
        $start = $pos;
        $node = match ($char) {
            '{' => self::object($json, $pos, $depth + 1),
            '[' => self::array($json, $pos, $depth + 1),
            default => self::literal($json, $pos),
        };
        if ($node === null || $node->type !== JsonNode::OBJECT && $node->type !== JsonNode::ARRAY) {
            return $node;
        }

        return new JsonNode($node->type, substr($json, $start, $pos - $start), $node->members, $node->items);
    }

    private static function object(string $json, int &$pos, int $depth): ?JsonNode
    {
        $pos++;
        $members = [];
        self::space($json, $pos);
        if (($json[$pos] ?? '') === '}') {
            $pos++;

            return new JsonNode(JsonNode::OBJECT, '{}');
        }
        do {
            self::space($json, $pos);
            $key = self::literal($json, $pos);
            self::space($json, $pos);
            if ($key === null || $key->type !== JsonNode::STRING || ($json[$pos++] ?? '') !== ':') {
                return null;
            }
            $value = self::value($json, $pos, $depth);
            if ($value === null) {
                return null;
            }
            $members[] = [$key->raw, $key->text(), $value];
            self::space($json, $pos);
            $next = $json[$pos++] ?? '';
        } while ($next === ',');

        return $next === '}' ? new JsonNode(JsonNode::OBJECT, '', $members) : null;
    }

    private static function array(string $json, int &$pos, int $depth): ?JsonNode
    {
        $pos++;
        $items = [];
        self::space($json, $pos);
        if (($json[$pos] ?? '') === ']') {
            $pos++;

            return new JsonNode(JsonNode::ARRAY, '[]');
        }
        do {
            $value = self::value($json, $pos, $depth);
            if ($value === null) {
                return null;
            }
            $items[] = $value;
            self::space($json, $pos);
            $next = $json[$pos++] ?? '';
        } while ($next === ',');

        return $next === ']' ? new JsonNode(JsonNode::ARRAY, '', [], $items) : null;
    }

    private static function literal(string $json, int &$pos): ?JsonNode
    {
        foreach (['true', 'false', 'null'] as $word) {
            if (substr_compare($json, $word, $pos, strlen($word)) === 0) {
                $pos += strlen($word);

                return JsonNode::scalar($word);
            }
        }
        if (($json[$pos] ?? '') === '"') {
            return self::string($json, $pos);
        }
        $match = [];
        $found = preg_match(self::NUMBER, $json, $match, 0, $pos);
        if ($found === false) {
            // an engine error is not an answer: "no match" would make valid JSON read as invalid
            throw new RuntimeException('JSON number: ' . preg_last_error_msg());
        }
        if ($found === 0) {
            return null;
        }
        $pos += strlen($match[0]);

        return JsonNode::scalar($match[0]);
    }

    /**
     * A string, scanned without a regex: a pattern repeated once per character runs out of PCRE's stack on long
     * strings (8 KB with JIT), which would make valid JSON read as invalid.
     */
    private static function string(string $json, int &$pos): ?JsonNode
    {
        $start = $pos++;
        while (true) {
            $pos += strcspn($json, self::STOPS, $pos);
            $char = $json[$pos] ?? '';
            if ($char === '"') {
                $pos++;

                return JsonNode::scalar(substr($json, $start, $pos - $start));
            }
            if ($char !== '\\' || ! self::escape($json, $pos)) {
                return null;   // a control character, a bad escape, or the end of the text
            }
        }
    }

    /**
     * Steps over the escape at $pos (`\n`, `\u00e9`, ...) when it is one JSON allows.
     */
    private static function escape(string $json, int &$pos): bool
    {
        if (strspn($json, '"\\/bfnrt', $pos + 1, 1) === 1) {
            $pos += 2;

            return true;
        }
        $hex = substr($json, $pos + 2, 4);
        if (($json[$pos + 1] ?? '') === 'u' && strspn($hex, '0123456789abcdefABCDEF') === 4) {
            $pos += 6;

            return true;
        }

        return false;
    }

    private static function space(string $json, int &$pos): void
    {
        $pos += strspn($json, " \t\r\n", $pos);
    }
}
