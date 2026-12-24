<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\OAuth;

use LogicException;
use Noirapi\Config;
use Noirapi\Lib\Mcp\Mcp;
use Noirapi\Lib\Request;

/**
 * The project's OAuthApplication (set by Routes::oauth() or use(), or named by the config's `oauth.application`; else
 * the MCP server's McpApplication) and the services built from it: the framework's OAuth endpoints, the project's
 * consent page (authorization()), its device approval page (devices()) and its API routes (bearer()).
 */
final class OAuthServer
{
    /** @var class-string<OAuthApplication>|OAuthApplication|null the class until first use, then the instance */
    private static string|OAuthApplication|null $application = null;

    /**
     * @param class-string<OAuthApplication>|OAuthApplication|null $application made on first use; null forgets it
     *
     * @psalm-impure
     */
    public static function use(string|OAuthApplication|null $application): void
    {
        self::$application = $application;
    }

    /**
     * @psalm-impure
     */
    public static function application(): OAuthApplication
    {
        self::$application ??= self::configured();
        if (is_string(self::$application)) {
            self::$application = new (self::$application)();
        }
        if (self::$application !== null) {
            return self::$application;
        }

        try {
            return Mcp::application();
        } catch (LogicException $e) {
            throw new LogicException('No OAuth application: set `oauth.application` (or `mcp.application`) in the'
                . ' config, or call Routes::oauth(), Routes::register() or OAuthServer::use()', 0, $e);
        }
    }

    /** The authorization endpoint behind the project's consent page. */
    public static function authorization(Request $request): Authorization
    {
        $app = self::application();
        $store = $app->store();

        return new Authorization($app->oauth($request), $store, new ClientDocuments($store), $request);
    }

    public static function tokens(Request $request): Tokens
    {
        $app = self::application();

        return new Tokens(
            $app->oauth($request),
            $app->store(),
            static fn (string $subject): bool => $app->account($subject) !== null,
        );
    }

    /**
     * The device flow (RFC 8628) on the project's approval page: pending(), approve(), deny().
     *
     * @throws LogicException when the application's store keeps no device codes (not a HasDeviceStore)
     */
    public static function devices(Request $request): DeviceApproval
    {
        $app = self::application();

        return new DeviceApproval($app->oauth($request), $app->store());
    }

    public static function registration(Request $request): Registration
    {
        $app = self::application();

        return new Registration($app->store(), $app->oauth($request));
    }

    /**
     * The caller of one of the project's API routes: an "Authorization: Bearer" access token for resource $resource
     * (a name from OAuthConfig::resources(), e.g. 'api'), approved for every scope in $scopes (OAuthConfig's
     * impliedScopes count), of an account the project still allows. Otherwise a BearerError: 401 with the resource's
     * metadata URL (RFC 6750, RFC 9728), or 403 insufficient_scope. Route answers it as JSON.
     *
     * @throws BearerError
     * @throws LogicException when the config has no resource $resource
     */
    public static function bearer(Request $request, string $resource, string ...$scopes): Bearer
    {
        $app = self::application();
        $config = $app->oauth($request);
        $url = $config->resources()[$resource] ?? throw new LogicException('OAuthConfig has no resource ' . $resource);
        $authorization = $request->header('Authorization');
        $grant = new Tokens($config, $app->store())->authenticate($authorization, $url);
        $account = $grant === null ? null : $app->account($grant->subject);
        if ($grant === null || $account === null) {
            throw BearerError::unauthorized($config->resourceMetadataUrl($resource), $authorization !== null
                && $authorization !== '');
        }
        $required = implode(' ', $scopes);
        if ($scopes !== [] && ! $config->narrows($grant->scope, $required)) {
            throw BearerError::insufficientScope($config->resourceMetadataUrl($resource), $required);
        }

        return new Bearer($grant, $account);
    }

    /**
     * The `oauth.application` config value, when it names an OAuthApplication class (the project's own config file,
     * checked against the interface).
     *
     * @return class-string<OAuthApplication>|null
     *
     * @psalm-taint-escape callable
     *
     * @psalm-impure
     */
    private static function configured(): ?string
    {
        /** @var mixed $class */
        $class = Config::get('oauth.application');

        return is_string($class) && is_subclass_of($class, OAuthApplication::class) ? $class : null;
    }
}
