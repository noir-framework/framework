# OAuth for a project's own API

The framework's OAuth 2.1 authorization server (`Noirapi\Lib\Mcp\OAuth`, the one behind the [MCP server](mcp.md))
also issues tokens for a project's own API. A project can use it with an MCP server or without one. Since 2.10.

- **Resources.** A token is for one or more resources (RFC 8707 audiences): the MCP endpoint and any paths the
  project names, such as `/api`. A token is only accepted where its resources say.
- **The guard.** `OAuthServer::bearer()` checks an API route's bearer token: its resource, its scopes and the
  account. It answers the caller as RFC 6750 asks.
- **Everything else is shared with MCP:** PKCE S256, dynamic registration and Client ID Metadata Documents,
  rotating refresh tokens, revocation, the consent page and the `Store`.

## Set up

1. **Name the resources** in `OAuthConfig`. Each name maps to a path on the issuer. `mcp` is reserved for the MCP
   endpoint:

   ```php
   new OAuthConfig(OAuthConfig::issuerFor($request), ['invoices', 'invoices:read'], 'My App', '/account/connect',
       resources: ['api' => '/api']);
   ```

   `resources()` lists them as name => URL, with the MCP endpoint first unless `mcpPath` is `''` (a project
   without MCP). A request that names no resource gets the first one (`defaultResource()`).

2. **Provide the application.**
   - **With an MCP server:** nothing to add. `McpApplication` extends `OAuthApplication`, and
     `Routes::register()` serves the OAuth routes for every resource.
   - **Without MCP:** implement `OAuthApplication` (`oauth()`, `store()`, `account()`, as in
     [mcp.md](mcp.md#set-up)) and call `Routes::oauth($r, MyOAuth::class)` in `App\Route`. With a cached route
     dispatcher, also set `oauth: { application: App\Services\MyOAuth }` in the config.

   Call `Routes::register()` or `Routes::oauth()`, not both: they add the same routes.

   The routes:
   - `/.well-known/oauth-protected-resource[/<path>]`: the RFC 9728 metadata of each resource, for example
     `/.well-known/oauth-protected-resource/api`. Without a path it serves the default resource;
   - `/.well-known/oauth-authorization-server`;
   - `/oauth/register`, `/oauth/token` and `/oauth/revoke`.

3. **The consent page** is the same as for MCP ([mcp.md](mcp.md#set-up), step 3). Use
   `OAuthServer::authorization($this->request)` (`Mcp::authorization()` is the same thing).
   - **Several resources.** A client asks for them by repeating `resource` in the query string, but PHP's `$_GET`
     keeps only the last one. Parse the query with
     `Authorization::query((string) parse_url($this->request->uri, PHP_URL_QUERY))` instead of using
     `$this->request->get`.
   - **The resources asked for.** `$request->resources()` lists them. The form's `resource` field carries them back
     space-separated.
   - **The token endpoint** reads a repeated `resource` itself. It refuses (`invalid_target`) any resource that
     isn't on the code.

4. **Guard the API routes:**

   ```php
   #[SkipCsrf]                    // bearer tokens, not cookies: no CSRF token on POST/PUT/DELETE
   final class Api extends Controller
   {
       public function invoices(): Response
       {
           $caller = OAuthServer::bearer($this->request, 'api', 'invoices:read');
           // $caller->account: what OAuthApplication::account() answered for the token's subject
           // $caller->grant: subject, client (the app's client_id), scope, resources(), data
           ...
       }
   }
   ```

   `bearer()` throws a `BearerError`, which `Route` answers as JSON with its headers:
   - **401 `invalid_token`:** no token, an unknown or expired one, one for another resource, or an account that
     `account()` no longer allows. The answer carries
     `WWW-Authenticate: Bearer resource_metadata="<issuer>/.well-known/oauth-protected-resource/api"`, plus
     `error="invalid_token"` when a token was sent.
   - **403 `insufficient_scope`:** the connection wasn't approved for every scope asked. `impliedScopes` count, so
     `invoices` covers `invoices:read`.

   A resource name the config doesn't have is a programming error (`LogicException`).

## The project's own desktop app

A desktop app that signs in to its own web backend (RFC 8252: the system browser, PKCE and a loopback redirect) is a
first-party client. The config names it, so it needs no registration. Since 2.11.

```php
new OAuthConfig(OAuthConfig::issuerFor($request), ['invoices', 'invoices:read'], 'My App', '/account/connect',
    resources: ['api' => '/api'],
    clients: [new FirstPartyClient('desktop', 'My App for Windows', ['http://127.0.0.1/callback'], ['api'],
        accessTtl: 900, refreshTtl: 90 * 86_400)]);
```

- **client_id:** 3 to 64 lowercase letters, digits and `.-_`, such as `desktop`. It can't be 32 hex digits (a
  registered app's) or a URL (a metadata document's). It is a public client: no secret, PKCE S256.
- **Redirect URIs:** `http://127.0.0.1/<path>` or `http://[::1]/<path>`, without a port. At sign-in the app may use
  any port (RFC 8252 section 7.3). `localhost` is refused (section 8.3); dynamically registered MCP clients may
  still use it.
- **Resources and scopes:** the names it may get (none means all). A request without them gets the first resource
  and all its scopes; a resource outside them is `invalid_target`, and other scopes are left out.
- **Lifetimes:** `accessTtl` and `refreshTtl` replace the config's for this app's tokens, also when they are
  refreshed.
- **The store:** the first sign-in writes the app to `oauth_clients` (grants refer to its row) and rewrites the row when
  the name or redirect URIs change. The row looks like a metadata document's (`auth_method` `none`, `fetched_at` set),
  so the cleanup of unapproved registrations leaves it alone. No schema change.
- **Removed from the config:** the token endpoint no longer knows the app, so its refresh tokens stop working.
  Access tokens it already has stay valid until they expire.

**The consent page.** `$request->firstParty` is true for such an app. The page can then ask for one click, such as
"Sign in to My App for Windows?", instead of listing what the app may do. Still render the page and wait for the
click, behind the user's own sign-in and CSRF token: any program on the user's computer can send this client_id and
listen on a loopback port, so the click is what shows that the user started the sign-in (RFC 8252 section 8.6).

## Notes

- **Grant::$resource is space-separated.** It holds the token's resource URLs (`resources()` splits them, and
  `isFor($url)` tests one). `Tokens::authenticate($header, $url)` checks a token against any resource. Without
  `$url` it checks against the MCP endpoint, as the MCP server does.
- **Access tokens are opaque** (64 hex). Each API request costs one store lookup, by the token's hash.
- **One application per project.** `OAuthServer::application()` takes, in this order:
  1. the application given to `OAuthServer::use()` or `Routes::oauth()`;
  2. the config's `oauth.application`;
  3. the MCP server's application.
