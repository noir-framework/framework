<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

/**
 * One connection: an account (subject) that approved an app, with the scope and resources its tokens are for
 * (space-separated URLs, RFC 8707 audiences), and the data the consent page attached to it (Authorization::approve();
 * [] when none). The data never reaches the app. $client is the app's client_id, $clientId its row id.
 */
final readonly class Grant
{
    /**
     * @param array<array-key, mixed> $data
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public int $id,
        public int $clientId,
        public string $subject,
        public string $scope,
        public string $resource,
        public string $createdAt,
        public ?string $usedAt = null,
        public string $clientName = '',
        public array $data = [],
        public string $client = '',
    ) {
    }

    /**
     * The resource URLs the connection's tokens are for.
     *
     * @return list<string>
     *
     * @psalm-mutation-free
     */
    public function resources(): array
    {
        return array_values(array_filter(explode(' ', $this->resource)));
    }

    /**
     * Whether the connection's tokens are for resource URL $resource.
     *
     * @psalm-mutation-free
     */
    public function isFor(string $resource): bool
    {
        return in_array($resource, $this->resources(), true);
    }
}
