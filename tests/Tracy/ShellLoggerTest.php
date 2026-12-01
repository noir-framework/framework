<?php

declare(strict_types=1);

namespace Noirapi\Tests\Tracy;

use LogicException;
use Noirapi\Lib\Tracy\ShellLogger;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tracy\ILogger;

final class ShellLoggerTest extends TestCase
{
    private string $log;
    private string|false $previous;

    #[Before]
    public function sendErrorLogToAFile(): void
    {
        $this->log = sys_get_temp_dir() . '/noirapi-shell-log-' . bin2hex(random_bytes(4));
        $this->previous = ini_set('error_log', $this->log);
    }

    #[After]
    public function restoreErrorLog(): void
    {
        ini_set('error_log', (string) $this->previous);
        if (is_file($this->log)) {
            unlink($this->log);
        }
    }

    public function testOnlyTheDesktopShellGetsIt(): void
    {
        self::assertInstanceOf(ShellLogger::class, ShellLogger::forSapi('noirapi-shell'));
        self::assertNull(ShellLogger::forSapi('fpm-fcgi'));
        self::assertNull(ShellLogger::forSapi('cli'));
    }

    public function testEntriesGoToPhpsOwnLog(): void
    {
        $logger = new ShellLogger();
        $logger->log('Latte template not prebuilt', ILogger::WARNING);
        $error = new RuntimeException('no statement', 0, new LogicException('bad state'));
        $line = __LINE__ - 1;
        $logger->log($error, ILogger::EXCEPTION);

        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('WARNING: Latte template not prebuilt', $log);
        self::assertStringContainsString('EXCEPTION: RuntimeException: no statement in ' . __FILE__ . ':' . $line, $log);
        self::assertStringContainsString('caused by LogicException: bad state', $log);
        self::assertMatchesRegularExpression('/^#0 /m', $log, 'with its stack trace');
    }
}
