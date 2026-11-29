<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use Noirapi\Lib\Request;

/**
 * What a project gives the framework's OAuth 2.1 authorization server (OAuthServer::use(), Routes::oauth(), or config
 * `oauth.application`): its settings and store, and the account behind a token's subject. McpApplication extends it,
 * so a project with an MCP server already is one.
 */
interface OAuthApplication
{
    public function oauth(Request $request): OAuthConfig;

    public function store(): Store;

    /**
     * The account behind subject $subject (what the consent page approved for), or null when it may no longer use
     * the server (disabled, deleted, no longer the right role): its tokens then stop at once.
     */
    public function account(string $subject): ?object;
}
