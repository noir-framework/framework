<?php

declare(strict_types=1);

namespace Noirapi\Lib\Tracy;

use Override;
use Throwable;
use Tracy\ILogger;
use Tracy\Logger;

use function error_log;
use function strtoupper;

/**
 * Tracy's log for an app inside the desktop shell: every entry goes to PHP's own log (error_log()), which the shell
 * writes to logs/php.log next to each request's line, instead of Tracy's files beside it (exception.log, error.log,
 * warning.log and an exception-*.html for each exception). One log for the whole app. An exception keeps its stack
 * trace; nothing is e-mailed.
 *
 * @psalm-api
 */
final class ShellLogger implements ILogger
{
    /** PHP_SAPI of the desktop shell's embedded PHP. */
    public const string SAPI = 'noirapi-shell';

    /**
     * The logger for PHP running under $sapi: this one inside the desktop shell, none (Tracy's own) elsewhere.
     *
     * @psalm-pure
     */
    public static function forSapi(string $sapi): ?self
    {
        return $sapi === self::SAPI ? new self() : null;
    }

    /**
     * @psalm-impure
     */
    #[Override]
    public function log(mixed $value, string $level = self::INFO): ?string
    {
        $text = Logger::formatMessage($value);
        if ($value instanceof Throwable) {
            $text .= "\n" . $value->getTraceAsString();
        }
        error_log(strtoupper($level) . ': ' . $text);

        return null;
    }
}
