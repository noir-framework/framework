<?php

declare(strict_types=1);

namespace Noirapi\Lib\SignIn;

/**
 * How the sign-in client reaches the server: a form POST, answered with a status and a body. CurlTransport in an app,
 * a fake in tests.
 *
 * @psalm-api
 */
interface Transport
{
    /**
     * @param array<string, string> $form
     * @return array{int, string} the status and the body (0 and the reason when the server was not reached)
     *
     * @psalm-impure
     */
    public function post(string $url, array $form): array;
}
