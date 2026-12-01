<?php

declare(strict_types=1);

namespace Noirapi\Tests\SignIn;

use Noirapi\Lib\SignIn\Transport;
use Override;

/**
 * Answers from a queue and keeps every request, for the sign-in tests.
 */
final class FakeTransport implements Transport
{
    /** @var list<array{string, array<string, string>}> */
    public array $sent = [];

    /**
     * @param list<array{int, string}> $replies
     */
    public function __construct(private array $replies = [])
    {
    }

    /**
     * @param array<array-key, mixed> $json
     */
    public function answer(int $status, array $json): self
    {
        $this->replies[] = [$status, (string) json_encode($json)];

        return $this;
    }

    #[Override]
    public function post(string $url, array $form): array
    {
        $this->sent[] = [$url, $form];

        return array_shift($this->replies) ?? [0, 'no answer queued'];
    }
}
