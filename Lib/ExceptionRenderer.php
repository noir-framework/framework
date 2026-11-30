<?php

declare(strict_types=1);

namespace Noirapi\Lib;

use Throwable;
use Tracy\Debugger;
use Tracy\ILogger;

class ExceptionRenderer
{
    /**
     * Render an unhandled exception into the appropriate error response format
     * based on the response's current content type.
     *
     * A client that reads a structured error (JSON, XML, text/plain) gets a logged 500 in that format.
     * Anything else (HTML, and also a PDF, CSV, ZIP or other download the controller had started) is
     * re-thrown to Tracy: its page in dev mode, its production page or errorTemplate otherwise. Nothing of
     * the response has been sent yet (Kernel emits it after Route::serve() returns), so its headers and
     * body file are simply dropped; an empty 500 would hide the error even in dev mode.
     *
     * @throws Throwable unless the response is JSON, XML or text/plain
     */
    public static function render(Throwable $exception, Response $response): Response
    {
        $type = $response->getContentType();

        if (! self::isStructured($type)) {
            throw $exception;
        }

        Debugger::log($exception, ILogger::EXCEPTION);
        $response->withStatus(500);

        if (str_starts_with($type, Response::TYPE_JSON)) {
            return $response
                ->setContentType(Response::TYPE_JSON)
                ->setBody(['ok' => false, 'message' => 'Internal Server Error']);
        }

        if (str_starts_with($type, Response::TYPE_XML)) {
            return $response
                ->setContentType(Response::TYPE_XML)
                ->setBody(['error' => ['ok' => 'false', 'message' => 'Internal Server Error']]);
        }

        return $response
            ->setContentType(Response::TYPE_TEXT)
            ->setBody('Internal Server Error');
    }

    /**
     * @psalm-pure
     */
    private static function isStructured(string $type): bool
    {
        foreach ([Response::TYPE_JSON, Response::TYPE_XML, Response::TYPE_TEXT] as $structured) {
            if (str_starts_with($type, $structured)) {
                return true;
            }
        }

        return false;
    }
}
