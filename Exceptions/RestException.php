<?php

declare(strict_types=1);

namespace Noirapi\Exceptions;

use Exception;

/**
 * A JSON answer: the message is the body, the code the status; Route adds the headers set with withHeader().
 *
 * @psalm-api
 */
class RestException extends Exception
{
    /** @var array<string, string> */
    protected array $headers = [];

    /**
     * @psalm-external-mutation-free
     */
    public function withHeader(string $name, string $value): static
    {
        $this->headers[$name] = $value;

        return $this;
    }

    /**
     * @return array<string, string>
     *
     * @psalm-mutation-free
     */
    public function headers(): array
    {
        return $this->headers;
    }
}
