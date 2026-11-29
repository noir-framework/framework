<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp;

use Noirapi\Lib\Mcp\OAuth\Grant;
use Noirapi\Lib\Mcp\OAuth\OAuthApplication;

/**
 * What a project gives the framework's MCP server (Mcp::use(), Routes::register()): who the server is, its OAuth
 * settings and store, the account behind a token's subject (OAuthApplication), and that account's tools. The
 * framework does the rest: both protocol eras, the headers, sign-in (metadata, registration, tokens), errors and rate
 * limits.
 */
interface McpApplication extends OAuthApplication
{
    public function server(): ServerInfo;

    /**
     * The tools $account (from account()) may use through this connection: $grant carries what the account approved
     * (scope, a space-separated list of OAuthConfig::$scopes), the app (clientName) and the connection's id, so a
     * read-only scope can leave the changing tools out.
     */
    public function tools(object $account, Grant $grant): ToolProvider;
}
