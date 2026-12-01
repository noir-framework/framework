<?php

declare(strict_types=1);

namespace Noirapi\Lib\SignIn;

use RuntimeException;

/**
 * A sign-in that did not end with tokens: the OAuth error code (`access_denied`, `expired_token`, `invalid_grant`,
 * `timeout`, `cancelled`, …) and what the server or the shell said.
 *
 * @psalm-api
 */
final class SignInError extends RuntimeException
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(public readonly string $error, string $description = '')
    {
        parent::__construct($description !== '' ? "$error: $description" : $error);
    }
}
