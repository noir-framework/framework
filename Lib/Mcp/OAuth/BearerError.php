<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use Noirapi\Exceptions\RestException;

/**
 * An API request OAuthServer::bearer() refused: 401 (no, unknown, expired or wrong-audience token, or an account the
 * project no longer allows) or 403 (a scope missing), with the RFC 6750 WWW-Authenticate challenge that points at the
 * resource's metadata (RFC 9728). Route answers it as JSON, with its headers.
 */
final class BearerError extends RestException
{
    /**
     * @psalm-mutation-free
     */
    private function __construct(string $body, int $status, string $challenge)
    {
        parent::__construct($body, $status);
        $this->headers = ['WWW-Authenticate' => $challenge, 'Cache-Control' => 'no-store'];
    }

    /**
     * @psalm-pure
     */
    public static function unauthorized(string $metadataUrl, bool $sentToken): self
    {
        $challenge = 'Bearer resource_metadata="' . $metadataUrl . '"' . ($sentToken ? ', error="invalid_token"' : '');

        return self::make(401, 'invalid_token', $sentToken ? 'The access token is invalid or expired' : 'Sign in'
            . ' first', $challenge);
    }

    /**
     * @psalm-pure
     */
    public static function insufficientScope(string $metadataUrl, string $scope): self
    {
        $challenge = 'Bearer error="insufficient_scope", scope="' . $scope . '", resource_metadata="' . $metadataUrl
            . '"';

        return self::make(403, 'insufficient_scope', 'This needs the scope ' . $scope, $challenge);
    }

    /**
     * @psalm-pure
     */
    private static function make(int $status, string $error, string $description, string $challenge): self
    {
        $body = json_encode(['error' => $error, 'error_description' => $description], JSON_UNESCAPED_SLASHES);

        return new self($body === false ? '{}' : $body, $status, $challenge);
    }
}
