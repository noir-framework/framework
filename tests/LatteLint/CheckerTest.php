<?php

declare(strict_types=1);

namespace Noirapi\Tests\LatteLint;

use Noirapi\Lib\LatteLint\Checker;
use Noirapi\Lib\LatteLint\CheckResult;
use Noirapi\Tests\Support\TempApp;
use Override;
use PHPUnit\Framework\TestCase;

final class CheckerTest extends TestCase
{
    private TempApp $app;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/Fixtures/checker/Lintshop.php';
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->app->remove();
    }

    public function testCorrectTemplatesGiveNoWarnings(): void
    {
        $result = $this->check([
            'index' => <<<'LATTE'
                {varType array $items}
                {varType array<string, int> $map}
                {varType array{id: int, name: string} $shape}
                {foreach $items as [$id, $name]}{$id} {$name}{/foreach}
                {foreach $items as ['x' => $inner]}{$inner}{/foreach}
                {$shape['id']} {count($map)}
                {do $local = 1}{$local}
                {include '_row.latte', item: 1}
                {include 'parts/_deep.latte'}
                {include '../lintshop/_up.latte'}
                {include file '_file.latte'}
                LATTE,
            '_row' => '{$item}',
            '_up' => '{count($items)}',
            '_file' => '{count($items)}',
            'parts/_deep' => '{count($items)}',
            'dynamic' => '{varType int $a}{$a}',
            'merged' => '{varType int $a}{varType int $b}{$a}{$b}',
            'list' => '{varType array $items}{count($items)}',
            'added' => '{varType array $items}{varType int $extra}{count($items)}{$extra}',
        ]);

        self::assertSame([], self::messages($result->getWarnings()));
        self::assertSame([], self::messages($result->getErrors()));
    }

    public function testMistakesAreStillFound(): void
    {
        $warnings = implode("\n", self::messages($this->check([
            'wrong' => '{varType int $declared}{$declared}{$typo}',
            '_row' => '{$nobodyPassesThis}',
        ])->getWarnings()));

        foreach (['$passed', '$declared', '$typo', '$nobodyPassesThis'] as $name) {
            self::assertStringContainsString($name, $warnings);
        }
    }

    public function testTemplatesAreFoundAtAnyDepth(): void
    {
        $errors = $this->check(['a/b/c/broken' => '{if true}'])->getErrors();

        self::assertCount(1, $errors);
        self::assertStringEndsWith('a/b/c/broken.latte', $errors[0]['file']);
    }

    /**
     * @param array<string, string> $templates name under app/views/lintshop => source
     */
    private function check(array $templates): CheckResult
    {
        $files = [];
        foreach ($templates as $name => $source) {
            $files["app/views/lintshop/$name.latte"] = $source;
        }
        $this->app = new TempApp($files);
        $app = $this->app->root . '/app';

        return new Checker($app . '/views', $app . '/layouts', __DIR__ . '/Fixtures/checker')->run();
    }

    /**
     * @param array<array-key, array{message: string, ...}> $entries
     * @return list<string>
     */
    private static function messages(array $entries): array
    {
        return array_values(array_map(static fn (array $entry): string => $entry['message'], $entries));
    }
}
