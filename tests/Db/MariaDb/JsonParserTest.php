<?php

declare(strict_types=1);

namespace Noirapi\Tests\Db\MariaDb;

use Noirapi\Lib\Db\MariaDb\JsonNode;
use Noirapi\Lib\Db\MariaDb\JsonParser;
use Noirapi\Lib\PDO\Connector;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The JSON grammar behind the MariaDB dialect's JSON functions, beyond what the MariaDB parity cases reach: long
 * strings, where a regex runs out of PCRE's stack, and the edges of strings and escapes.
 */
#[CoversClass(JsonParser::class)]
final class JsonParserTest extends TestCase
{
    public function testLongStrings(): void
    {
        foreach (['plain' => 'a', 'escapes' => "ab\n", 'unicode' => "é\u{1F600}", 'quotes' => '"\\/'] as $label => $unit) {
            $text = str_repeat($unit, 100_000);
            foreach ([json_encode($text), json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)] as $json) {
                $node = JsonParser::parse((string) $json);
                self::assertNotNull($node, $label);
                self::assertSame($text, $node->text(), $label);
            }
        }

        $document = (string) json_encode(['rawText' => str_repeat("OCR line\n", 2_000), 'pages' => 2]);
        self::assertSame(JsonNode::OBJECT, JsonParser::parse($document)?->type);
    }

    public function testStringsAndEscapes(): void
    {
        foreach (['""', '"é😀"', '"\"\\\\\/\b\f\n\r\t"', '"ü"', ' "a" '] as $valid) {
            self::assertSame(JsonNode::STRING, JsonParser::parse($valid)?->type, $valid);
        }
        foreach (['"', '"abc', '"a\\', '"\x"', '"\u12"', '"\u12G4"', "\"a\nb\"", "\"\x00\"", "\"\xff\"", '"a"b'] as $bad) {
            self::assertNull(JsonParser::parse($bad), json_encode($bad, JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
        }
        self::assertSame('a"b', JsonParser::parse('{"k": "a\"b"}')?->members[0][2]->text());
    }

    public function testCheckConstraintAcceptsLongJson(): void
    {
        $pdo = Connector::open('sqlite::memory:', null, null, null, Connector::DIALECT_MARIADB);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, result TEXT CHECK (result IS NULL OR json_valid(result)))');
        $insert = $pdo->prepare('INSERT INTO jobs (result) VALUES (?)');
        $insert->execute([json_encode(['rawText' => str_repeat("ab\n", 10_000)])]);

        self::assertSame(1, (int) $pdo->query('SELECT JSON_VALID(result) FROM jobs')?->fetchColumn());
    }
}
