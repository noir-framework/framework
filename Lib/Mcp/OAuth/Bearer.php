<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

/**
 * Who called an API route with a valid access token (OAuthServer::bearer()): the connection (subject, app as
 * $grant->client, scope, resources, the consent page's data) and the account the project's OAuthApplication::account()
 * answered for its subject.
 */
final readonly class Bearer
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(public Grant $grant, public object $account)
    {
    }
}
