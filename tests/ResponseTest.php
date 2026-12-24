<?php

declare(strict_types=1);

namespace Noirapi\Tests;

use Noirapi\Helpers\RestMessage;
use Noirapi\Lib\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class ResponseTest extends TestCase
{
    public function testDefaults(): void
    {
        $response = new Response();

        self::assertSame(200, $response->getStatus());
        self::assertSame(Response::TYPE_HTML, $response->getContentType());
        self::assertSame('', $response->getBody());
        self::assertNull($response->getLocation());
    }

    public function testScalarBodies(): void
    {
        self::assertSame('', new Response()->setBody(null)->getBody());
        self::assertSame('5', new Response()->setBody(5)->getBody());
        self::assertSame('1.5', new Response()->setBody(1.5)->getBody());
        self::assertSame('true', new Response()->setBody(true)->getBody());
        self::assertSame('false', new Response()->setBody(false)->getBody());
    }

    public function testInvalidBodies(): void
    {
        $this->expectException(RuntimeException::class);
        new Response()->setBody(static fn (): int => 1);
    }

    public function testJson(): void
    {
        $response = new Response()->setContentType(Response::TYPE_JSON)->setBody(['a' => 1, 'b' => [true]]);

        self::assertSame(['a' => 1, 'b' => [true]], json_decode($response->getBody(), true));
    }

    public function testObjectBodies(): void
    {
        $stringable = new class () {
            public function __toString(): string
            {
                return 'str';
            }
        };
        self::assertSame('str', new Response()->setBody($stringable)->getBody());

        $plain = new stdClass();
        $plain->x = 1;
        $json = new Response()->setContentType(Response::TYPE_JSON)->setBody($plain);
        self::assertSame(['x' => 1], json_decode($json->getBody(), true));
    }

    public function testHtmlArrayBody(): void
    {
        self::assertSame('a' . PHP_EOL . 'b', new Response()->setBody(['a', 'b'])->getBody());
    }

    public function testAppendBody(): void
    {
        self::assertSame('ab', new Response()->setBody('a')->appendBody('b')->getBody());
        self::assertSame(['a' => 1, 'b' => 2], new Response()->setBody(['a' => 1])->appendBody(['b' => 2])->getRawBody());

        $first = new stdClass();
        $first->nested = new stdClass();
        $first->nested->a = 1;
        $second = new stdClass();
        $second->nested = new stdClass();
        $second->nested->b = 2;
        $second->top = 3;

        $merged = new Response()->setBody($first)->appendBody($second)->getRawBody();
        self::assertEquals((object) ['nested' => (object) ['a' => 1, 'b' => 2], 'top' => 3], $merged);

        $this->expectException(RuntimeException::class);
        new Response()->setBody('a')->appendBody(['b']);
    }

    public function testCsv(): void
    {
        $response = new Response()->setContentType(Response::TYPE_CSV)->setBody([
            ['id' => 1, 'name' => 'Ann, Lee'],
            ['id' => 2, 'name' => 'Bob'],
        ]);

        self::assertSame("\xEF\xBB\xBFid,name\n1,\"Ann, Lee\"\n2,Bob\n", $response->getBody());

        $noHeader = new Response()->setContentType(Response::TYPE_CSV)->disableCsvHeader()->setBody([['x' => 1]]);
        $noHeader->csv_utf8_bom = '';
        self::assertSame("1\n", $noHeader->getBody());
    }

    /**
     * Backslashes are plain text to a spreadsheet: a quote after one must still be doubled, or the cell ends there.
     */
    public function testCsvCellsStayWhole(): void
    {
        $row = ['x\\",=HYPERLINK(1),"y', '5'];
        $response = new Response()->setContentType(Response::TYPE_CSV)->disableCsvHeader()->setBody([$row]);
        $response->csv_utf8_bom = '';

        self::assertSame($row, str_getcsv(rtrim($response->getBody()), ',', '"', ''));
    }

    public function testCsvFormulas(): void
    {
        $rows = [['=1+1', '+cmd', '@x', '-5', '-5 apples', 'a=b', 7, null]];
        $csv = static fn (Response $response): array => str_getcsv(
            rtrim(substr($response->setContentType(Response::TYPE_CSV)->disableCsvHeader()->setBody($rows)->getBody(), 3)),
            ',',
            '"',
            '',
        );

        self::assertSame(['=1+1', '+cmd', '@x', '-5', '-5 apples', 'a=b', '7', ''], $csv(new Response()));
        self::assertSame(
            ["'=1+1", "'+cmd", "'@x", '-5', "'-5 apples", 'a=b', '7', ''],
            $csv(new Response()->withoutCsvFormulas()),
        );
    }

    /**
     * As text/html, a browser that opens the address would run what a value says.
     */
    public function testARestEnvelopeIsJson(): void
    {
        $envelope = RestMessage::new(success: true, message: '<img src=x onerror=alert(1)>', next: null, message_tag: null);
        $response = new Response()->setBody($envelope);

        self::assertSame(Response::TYPE_JSON, $response->getHeaders()['Content-Type'] ?? null);
        self::assertStringNotContainsString('<', $response->getBody());
        self::assertSame('<img src=x onerror=alert(1)>', json_decode($response->getBody(), true)['message']);

        $own = new Response()->setContentType('application/problem+json')->setBody($envelope);
        self::assertSame('application/problem+json', $own->getHeaders()['Content-Type']);
        self::assertArrayNotHasKey('Content-Type', new Response()->setBody('<p>')->getHeaders());
    }

    public function testXml(): void
    {
        $xml = new Response()->setContentType(Response::TYPE_XML)->setXmlRoot('<items/>')->setBody(['item' => ['name' => 'a']]); //phpcs:ignore

        self::assertStringContainsString('<items><item><name>a</name></item></items>', $xml->getBody());
    }

    public function testStatusLocationAndHeaders(): void
    {
        $response = new Response()->withStatus(302)->withLocation('/x')->addHeader('X-A', '1')->addHeader('X-B', '2');
        $response->removeHeader('X-B');
        $response->addHeaderCallback(static fn (): array => ['X-C' => '3']);

        self::assertSame(302, $response->getStatus());
        self::assertSame('/x', $response->getLocation());
        self::assertSame(['Location' => '/x', 'X-A' => '1', 'X-C' => '3'], $response->getHeaders());
    }

    public function testCookies(): void
    {
        $response = new Response()->addCookie('a', 'b', 100)->clearCookie('c');

        self::assertSame([
            'a' => ['key' => 'a', 'value' => 'b', 'expire' => 100, 'secure' => true, 'httponly' => true, 'samesite' => 'strict'], //phpcs:ignore
            'c' => ['key' => 'c', 'value' => '', 'expire' => 0, 'secure' => true, 'httponly' => true, 'samesite' => 'strict'], //phpcs:ignore
        ], $response->getCookies());
    }

    public function testFiles(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'noirapi-file-');
        file_put_contents($file, 'hello');

        try {
            $response = new Response()->sendFile($file)->downloadFile('report "Q1" ž.pdf');

            self::assertSame($file, $response->getBodyFile());
            self::assertSame('5', $response->getHeaders()['Content-Length']);
            self::assertSame(
                'attachment; filename="report _Q1_ __.pdf"; filename*=UTF-8\'\'report%20%22Q1%22%20%C5%BE.pdf',
                $response->getHeaders()['Content-Disposition'],
            );
            self::assertStringStartsWith('inline; filename="a.png"', new Response()->inlineFile('a.png')->getHeaders()['Content-Disposition']); //phpcs:ignore
        } finally {
            unlink($file);
        }

        $this->expectException(RuntimeException::class);
        new Response()->sendFile('/nonexistent/file');
    }

    public function testTextNamedLikeAFunction(): void
    {
        self::assertSame('date', new Response()->setBody('date')->getBody());
        self::assertSame(['DateTime', 'format'], new Response()->setBody(['DateTime', 'format'])->getRawBody());

        $this->expectException(RuntimeException::class);
        new Response()->setBody(static fn (): string => 'x');
    }

    public function testEmptyCsv(): void
    {
        self::assertSame("\xEF\xBB\xBF", new Response()->setContentType(Response::TYPE_CSV)->setBody([])->getBody());

        $response = new Response()->setContentType(Response::TYPE_CSV)->setBody([]);
        $response->csv_utf8_bom = '';
        self::assertSame('', $response->getBody());
    }

    public function testXmlValues(): void
    {
        $xml = new Response()->setContentType(Response::TYPE_XML)->setBody([
            'id' => 5, 'name' => 'Tom & <Co>', 'ok' => false, 'none' => null, 'tag' => ['a', 'b'], 'row' => [['id' => 1], ['id' => 2]],
        ])->getBody();

        self::assertStringContainsString(
            '<id>5</id><name>Tom &amp; &lt;Co&gt;</name><ok>false</ok><none/><tag>a</tag><tag>b</tag>'
                . '<row><id>1</id></row><row><id>2</id></row>',
            str_replace('<none></none>', '<none/>', $xml),
        );
    }
}
