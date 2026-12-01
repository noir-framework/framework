<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp;

use FastRoute\RouteCollector;
use Noirapi\Lib\Mcp\Http\McpController;
use Noirapi\Lib\Mcp\Http\OAuthController;
use Noirapi\Lib\Mcp\OAuth\OAuthApplication;
use Noirapi\Lib\Mcp\OAuth\OAuthServer;

/**
 * The routes in one call from the project's App\Route.
 *
 * - register(): the MCP server: the endpoint ($mcpPath, POST; GET and DELETE answer 405) and the OAuth routes.
 * - oauth(): only the OAuth routes, for a project whose tokens are for its own API (no MCP server).
 *
 * The OAuth routes are the metadata under /.well-known/ (each resource's, RFC 9728, and the authorization server's,
 * RFC 8414) and /oauth/register, /oauth/token, /oauth/revoke, /oauth/device_authorization (RFC 8628; it answers
 * unsupported_grant_type unless OAuthConfig::$devicePath is set). The consent page (OAuthConfig::$authorizationPath) is
 * the project's own route. Call one of the two, not both.
 */
final class Routes
{
    /**
     * @param class-string<McpApplication>|McpApplication $application
     */
    public static function register(
        RouteCollector $routes,
        string|McpApplication $application,
        string $mcpPath = '/mcp',
    ): void {
        Mcp::use($application);
        $routes->addRoute(['POST', 'GET', 'DELETE'], $mcpPath, [McpController::class, 'handle']);
        self::endpoints($routes);
    }

    /**
     * @param class-string<OAuthApplication>|OAuthApplication $application
     */
    public static function oauth(RouteCollector $routes, string|OAuthApplication $application): void
    {
        OAuthServer::use($application);
        self::endpoints($routes);
    }

    private static function endpoints(RouteCollector $routes): void
    {
        $routes->get('/.well-known/oauth-protected-resource[/{resource:.+}]', [OAuthController::class,
            'protectedResource']);
        $routes->get('/.well-known/oauth-authorization-server', [OAuthController::class, 'authorizationServer']);
        $routes->post('/oauth/register', [OAuthController::class, 'register']);
        $routes->post('/oauth/token', [OAuthController::class, 'token']);
        $routes->post('/oauth/revoke', [OAuthController::class, 'revoke']);
        $routes->post('/oauth/device_authorization', [OAuthController::class, 'deviceAuthorization']);
    }
}
