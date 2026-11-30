<?php

declare(strict_types=1);

namespace Noirapi\Tests;

use Noirapi\Lib\ExceptionRenderer;
use Noirapi\Lib\Response;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tracy\Debugger;
use Tracy\ILogger;

final class ExceptionRendererTest extends TestCase
{
    private ILogger $previousLogger;

    /** @var list<mixed> */
    private array $logged = [];

    #[Before]
    public function captureLog(): void
    {
        $this->previousLogger = Debugger::getLogger();
        $logged = &$this->logged;
        Debugger::setLogger(new class ($logged) implements ILogger {
            /** @param list<mixed> $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log(mixed $value, string $level = self::INFO): void
            {
                $this->logged[] = $value;
            }
        });
    }

    #[After]
    public function restoreLog(): void
    {
        Debugger::setLogger($this->previousLogger);
    }

    /**
     * @return iterable<string, array{string, string, string|array<string, mixed>}>
     */
    public static function structured(): iterable
    {
        yield 'json' => [Response::TYPE_JSON, Response::TYPE_JSON, ['ok' => false, 'message' => 'Internal Server Error']];
        yield 'xml' => [
            Response::TYPE_XML,
            Response::TYPE_XML,
            ['error' => ['ok' => 'false', 'message' => 'Internal Server Error']],
        ];
        yield 'text' => [Response::TYPE_TEXT, Response::TYPE_TEXT, 'Internal Server Error'];
        yield 'text with charset' => ['text/plain; charset=utf-8', Response::TYPE_TEXT, 'Internal Server Error'];
    }

    /**
     * @param string|array<string, mixed> $body
     */
    #[DataProvider('structured')]
    public function testAStructuredResponseGetsALogged500(string $type, string $expectedType, string|array $body): void
    {
        $exception = new RuntimeException('boom');
        $response = new Response()->setContentType($type);

        $rendered = ExceptionRenderer::render($exception, $response);

        self::assertSame(500, $rendered->getStatus());
        self::assertSame($expectedType, $rendered->getContentType());
        self::assertSame($body, $rendered->getRawBody());
        self::assertSame([$exception], $this->logged);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rethrown(): iterable
    {
        yield 'html' => [Response::TYPE_HTML];
        yield 'pdf' => [Response::TYPE_PDF];
        yield 'csv' => [Response::TYPE_CSV];
        yield 'zip' => [Response::TYPE_ZIP];
        yield 'octet-stream' => [Response::TYPE_RAW];
        yield 'image' => ['image/png'];
    }

    /**
     * A download that fails before it is sent goes to Tracy like a page, not out as an empty 500.
     */
    #[DataProvider('rethrown')]
    public function testAnythingElseGoesToTracy(string $type): void
    {
        $exception = new RuntimeException('tampered file');
        $response = new Response()->setContentType($type);

        try {
            ExceptionRenderer::render($exception, $response);
            self::fail('expected the exception to be re-thrown');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertSame([], $this->logged, 'Tracy logs it, not the renderer');
    }
}
