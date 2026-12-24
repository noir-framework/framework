<?php

declare(strict_types=1);

namespace Noirapi\Tests;

use Noirapi\Tests\Support\TempApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which config a request gets. On many web servers SERVER_NAME is the client's Host header, so a stranger could ask
 * for a development config that was deployed with the rest.
 */
final class KernelConfigNameTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, string>, string, 2?: string}>
     */
    public static function requests(): iterable
    {
        $stranger = ['SERVER_NAME' => 'localhost', 'REMOTE_ADDR' => '8.8.8.8'];
        yield 'a stranger who says localhost' => [$stranger, 'off'];
        yield 'on this machine' => [['REMOTE_ADDR' => '127.0.0.1'] + $stranger, 'on'];
        yield 'on the private network' => [['REMOTE_ADDR' => '172.17.0.1'] + $stranger, 'on'];
        yield 'through a proxy' => [['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '8.8.8.8'] + $stranger, 'off'];
        yield 'CONFIG says so' => [$stranger, 'on', 'localhost'];
        yield 'a path' => [['SERVER_NAME' => '../config/localhost'] + $stranger, 'refused'];
        yield 'dots' => [['SERVER_NAME' => '..'] + $stranger, 'refused'];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('requests')]
    public function testDevModeOfAConfigTheHostChose(array $server, string $expected, string $config = ''): void
    {
        $app = new TempApp(['app/config/localhost.neon' => "dev: true\n"]);
        $code = 'require $argv[1]; $_SERVER = json_decode($argv[2], true); ob_start();'
            . ' try { Noirapi\Lib\Kernel::boot($argv[3]); $dev = Noirapi\Config::get("dev") ? "on" : "off"; }'
            . ' catch (RuntimeException) { $dev = "refused"; } while (ob_get_level() > 0) { ob_end_clean(); }'
            . ' fwrite(STDOUT, "[" . $dev . "]"); posix_kill(getmypid(), 9);';
        $process = proc_open(
            [PHP_BINARY, '-r', $code, dirname(__DIR__) . '/vendor/autoload.php', (string) json_encode($server), $app->root],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_diff_key(getenv(), ['CONFIG' => 1]) + ($config === '' ? [] : ['CONFIG' => $config]),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        proc_close($process);
        $app->remove();

        self::assertStringContainsString("[$expected]", $output, $errors);
    }
}
