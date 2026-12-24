<?php

declare(strict_types=1);

namespace Noirapi\Lib\Db\MariaDb;

/**
 * The rewriter's JSON rules (docs/sqlite-mariadb.md):
 * - every call of a MariaDB JSON function goes to its private name (`JSON_EXTRACT(` to `MARIADB_JSON_EXTRACT(`), so
 *   SQLite's own json_extract(), json_valid(), ... stay SQLite's for SQL that is not rewritten (execNative(), and the
 *   triggers, CHECKs and indexes stored in the schema);
 * - a JSON function's result passed straight into another JSON function is wrapped in MARIADB_JSON(), which marks
 *   it as JSON (Json::tag()), so `JSON_OBJECT('a', JSON_ARRAY(1))` embeds the array instead of quoting it, as MariaDB
 *   does.
 *
 * @psalm-api
 */
final class JsonWords
{
    /** the prefix of the private names the JSON functions are registered under (Functions::register()) */
    public const string PRIVATE_PREFIX = 'MARIADB_';

    /** every MariaDB JSON function registered on SQLite (JsonFunctions, JsonBuilders), called by its private name */
    public const array FUNCTIONS = ['JSON_EXTRACT', 'JSON_VALUE', 'JSON_QUERY', 'JSON_UNQUOTE', 'JSON_LENGTH',
        'JSON_TYPE', 'JSON_KEYS', 'JSON_CONTAINS', 'JSON_CONTAINS_PATH', 'JSON_VALID', 'JSON_OBJECT', 'JSON_ARRAY',
        'JSON_QUOTE', 'JSON_SET', 'JSON_INSERT', 'JSON_REPLACE', 'JSON_REMOVE', 'JSON_ARRAY_APPEND',
        'JSON_MERGE_PATCH'];

    /** functions whose result is JSON */
    private const array JSON_RESULTS = ['JSON_ARRAY', 'JSON_OBJECT', 'JSON_EXTRACT', 'JSON_QUERY', 'JSON_SET',
        'JSON_INSERT', 'JSON_REPLACE', 'JSON_REMOVE', 'JSON_ARRAY_APPEND', 'JSON_MERGE_PATCH', 'JSON_KEYS'];

    /**
     * @psalm-pure
     */
    public static function rewrite(TokenList $list): TokenList
    {
        $list = self::privateNames($list);
        $calls = [];
        foreach ($list->tokens as $index => [$type]) {
            if (
                $type === Tokenizer::WORD && in_array(self::publicName($list->upper($index)), self::JSON_RESULTS, true)
                && $list->upper($list->next($index)) === '(' && self::isJsonArgument($list, $index)
            ) {
                $calls[] = $index;
            }
        }
        // from the last call back, so earlier positions stay valid
        foreach (array_reverse($calls) as $index) {
            $close = $list->matching((int) $list->next($index));
            if ($close !== null) {
                $list = $list->replace($index, $close, Tokenizer::EXPR, 'MARIADB_JSON(' . $list->join($index, $close) . ')');
            }
        }

        return $list;
    }

    /**
     * Whether the call at $index is a whole argument of a JSON_* function.
     *
     * @psalm-pure
     */
    private static function isJsonArgument(TokenList $list, int $index): bool
    {
        $before = $list->previous($index);
        if ($before === null || ! in_array($list->upper($before), ['(', ','], true)) {
            return false;
        }
        $depth = 0;
        for ($at = $before; $at >= 0; $at--) {
            $depth += ['(' => -1, ')' => 1][$list->tokens[$at][1]] ?? 0;
            if ($depth < 0) {
                return str_starts_with(self::publicName($list->upper($list->previous($at))), 'JSON_');
            }
        }

        return false;
    }

    /**
     * Each call of a JSON function under its private name.
     *
     * @psalm-pure
     */
    private static function privateNames(TokenList $list): TokenList
    {
        foreach ($list->tokens as $index => [$type, $text]) {
            if (
                $type === Tokenizer::WORD && in_array(strtoupper($text), self::FUNCTIONS, true)
                && $list->upper($list->next($index)) === '('
            ) {
                $list = $list->replace($index, $index, Tokenizer::WORD, self::PRIVATE_PREFIX . strtoupper($text));
            }
        }

        return $list;
    }

    /**
     * `MARIADB_JSON_EXTRACT` as `JSON_EXTRACT`; any other name as it is.
     *
     * @psalm-pure
     */
    private static function publicName(string $upper): string
    {
        return str_starts_with($upper, self::PRIVATE_PREFIX . 'JSON_')
            ? substr($upper, strlen(self::PRIVATE_PREFIX))
            : $upper;
    }
}
