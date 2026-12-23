<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

/**
 * A Store that can end a connection whose authorization code or replaced refresh token was used again: MemoryStore and PdoStore do. With a
 * project's own Store that does not implement it, such a token is only refused.
 */
interface EndsReused
{
    /**
     * Ends app $clientId's connection whose refresh token hash starts with $family (32 hex digits) and whose refresh
     * token expires before $expiresBefore, a Unix time (one replaced just now expires later); false when there is none.
     */
    public function endReused(string $family, int $clientId, int $expiresBefore): bool;
}
