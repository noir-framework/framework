# Upgrading to noirapi/framework 2.18

Security fixes. Most apps need no code changes, but some of what follows changes what an app sees. In the submodule
layout run `composer dump-autoload` after the update: there are new classes. Check:

- **Messages in links** (`?message=...&type=...`) show only when they are signed. An app that sends visitors to another one
  with a message makes the link with `MessageLink::url()`, with the same `app_secret_key` in both apps
  (docs/controller.md). Until then, `url_messages: any` in the receiving app shows unsigned ones.
- **Cookies** set with `$response->addCookie()` go to this host only. If a subdomain, or `www.` next to the bare domain,
  has to read them, set `cookie_domain: example.com`. Visitors keep what they have until the cookie is set again.
- **Behind a proxy:** `X-Forwarded-Host` is now read only with `trust_forwarded_host: true`, or when `trusted_hosts` is set
  (and never from Cloudflare, which keeps the `Host`). If links or redirects show an internal host, let the proxy pass the
  original `Host` on, or set one of the two and `public_url` (docs/security.md).
- **`CONFIG` in production:** without it the host name chooses the config, and `dev: true` in it now counts only for
  clients on the machine or a private network. Set `CONFIG`, and `NOIRAPI_RELEASE=1`.
- **reCAPTCHA:** a form without the field is now refused. Where it is optional, use `nullable()` or `required(false)`.
- **Uploads:** `image/*` no longer accepts SVG; name `image/svg+xml` if you want it. Look at what `getFileName()` is used for:
  files should be stored under `safeName()` (docs/uploads.md).
- **Rate limits** without APCu and without `rate_limiter.storage` now work, in `temp/rate-limits.sqlite`, so `temp/` must be
  writable. `totp` allows 5 codes in 15 minutes. Limits of your own should count by `RateLimit::network($clientIp)`.
- **Sudo mode** ends with `Session::regenerate()`, unless it was granted in the same request.
- **`restMessage()`** answers have `Content-Type: application/json`. Scripts that parse the text as JSON themselves should
  check first whether their library now does it (jQuery does).
- **`MessageException` texts** are escaped in HTML answers, so markup in one shows as text.
- **CSV files** double a quote after a backslash. `$response->csv_escape = '\\'` brings the old form back.
- **Apps on SQLite with `dialect: mariadb`:** SQL built with `PDO::quote()` was not safe there. No change is needed, but data
  written through it may hold single backslashes where the user typed two.

OAuth and MCP servers:

- **The consent page must approve with a POST** from the same site. An approval by link gets an `OAuthError` (403). If the
  site has several addresses, set `public_url` or `csrf.allowed_origins`.
- **Show `$request->redirectHost()` on the consent page** (docs/mcp.md, step 3). The app chose its name itself.
- **Tools left out of `tools()`** can no longer be called. If a hidden tool was used on purpose, list it.
- `oauth_register` is limited to 60 an hour per address; `rate_limits: {oauth_register: false}` turns that off.
- On MySQL/MariaDB run `Lib/Mcp/OAuth/schema.mysql.sql` again (re-runnable): client ids are now compared exactly.

# Upgrading to noirapi/framework 2.17

Most apps need no code changes, and the database stays as it is.

- **Sign-in with GitHub and Google** now uses PKCE. Sign in once with each after the update. A class of your own that extends
  `GitHubProvider` or `GoogleProvider` and overrides `exchangeCode()` has to add `$this->pkceFields()` to the token request,
  or the provider refuses it.
- **A project's own `OAuthProvider`** works as before. If its service supports PKCE (S256), override `usesPkce()` to return
  true.
- **OAuth and MCP servers:** an app that sends its authorization code twice loses the connection made from it and has to be
  connected again. Before, only the second request failed.
- **Messages in links** (`?message=...&type=...`) still show by default. Set `url_messages: signed` in an app that gets none
  from another domain. In one that does, first make those links with `MessageLink::url()`, with the same `app_secret_key` in
  both apps (docs/controller.md).
- **Old password hashes** are renewed at sign-in once the app passes `rehash:` to `PasswordProvider` (docs/auth.md).

# Upgrading to noirapi/framework 2.16.1

No code changes are needed, but these fixes change what some apps see. Check:

- **`Expect2::Recaptcha()` now refuses tokens that Google refuses.** It accepted any text before. If a form stops working,
  its site key and `secret` do not belong together.
- **`latte-check` reads templates at any depth** under `app/views`, so with `--strict` it may report ones it never looked at.
- **SQLite with `dialect: mariadb`** answers more expressions as MariaDB does (CHANGELOG.md). A test that expected one of the
  old answers needs the new one.

# Upgrading to noirapi/framework 2.16

No code changes are needed.

- **OAuth and MCP servers:** a refresh token that was already replaced now ends its connection when it is used again more
  than 30 s after the refresh. Connected apps stay connected, and no column is new. Expired connections are now deleted when
  a new one is made; on MySQL/MariaDB add the index for that (use your prefix):

  ```sql
  ALTER TABLE `oauth_grants` ADD KEY IF NOT EXISTS `refresh_expires` (`refresh_expires`);
  ```

  After a downgrade to 2.15, apps that refreshed under 2.16 have to be connected again.
- **A project's own `Store`** keeps working. Implement `EndsReused` too, so that it ends such connections.
- **TOTP:** `verify()` and `verifyThrottled()` still accept a code again within its window. To accept each code once, use
  `verifyOnce()` and a column for the last step (docs/auth.md).
- **Tracy panels** show HTML in values as text. An app that put markup into a `GenericPanel` sees the tags.

# Upgrading to noirapi/framework 2.15.1

Most apps need no code changes, but these fixes change what some of them see. Check:

- **`Config::get('a.b')` no longer finds a top-level `b`** when the section `a` is missing. An app that reads
  `token.secret` while its config has only `secret` worked by accident and now gets null: move the setting into its
  section, or read it by its own name. Also, `false` and `0` in a section are now returned instead of the default.
- **A visitor who sends an unknown session ID gets a new one** with the `mysql`, `sqlite` and `memcached` session
  drivers, as `session.use_strict_mode` always promised. Existing sessions continue. Code that picks its own IDs
  with `session_id('...')` for a new session no longer gets that ID.
- **`{title}` escapes the title.** HTML entities in it still work; tags show as text.
- **`MagicLinkProvider::send()` and `sendEmail()` throw a `RuntimeException`** when the mail server refuses the mail or is
  down. Before, nothing told the app.
- **Flash messages are translated.** `Controller::message()` never was, because of a bug: texts that have a
  translation now show it.
- **`new Model($driver, $params)`** connects to the database in `$params`, also when another one of that driver is open.
- **Links in emails:** set `public_url` and build them with `$request->publicUrl()`, or set `trusted_hosts`
  (docs/security.md). `baseUrl()` is whatever `Host` the client sent.

# Upgrading to noirapi/framework 2.13

No code changes are needed. The OAuth device flow (RFC 8628, docs/oauth.md) is new and off by default; nothing
changes until `OAuthConfig::$devicePath` is set. To turn it on with `PdoStore` on MySQL/MariaDB, create the new
table first (re-runnable; use your prefix if `PdoStore` has another one):

```sql
CREATE TABLE IF NOT EXISTS `oauth_devices` (
    `device_hash` char(64) NOT NULL,
    `user_code_hash` char(64) NOT NULL,
    `client_id` bigint UNSIGNED NOT NULL COMMENT 'oauth_clients.id',
    `scope` varchar(255) NOT NULL,
    `resource` varchar(1000) NOT NULL COMMENT 'resource URLs, space-separated',
    `ip` varchar(45) NOT NULL COMMENT 'the device that asked',
    `created_at` datetime NOT NULL COMMENT 'UTC',
    `expires_at` datetime NOT NULL COMMENT 'UTC',
    `poll_interval` smallint UNSIGNED NOT NULL DEFAULT 5 COMMENT 'seconds',
    `polled_at` datetime DEFAULT NULL COMMENT 'UTC, the last poll',
    `status` enum('pending', 'approved', 'denied') NOT NULL DEFAULT 'pending',
    `user_id` varchar(255) DEFAULT NULL COMMENT 'the account subject, once approved',
    `data` text DEFAULT NULL COMMENT 'JSON, the approval page data',
    PRIMARY KEY (`device_hash`),
    UNIQUE KEY `user_code` (`user_code_hash`),
    KEY `expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

On SQLite the same columns work as `TEXT` / `INTEGER` (the framework ships no SQLite DDL for these tables).
Worth knowing:

- **The `Store` interface is unchanged.** A project's own `Store` offers the device flow by also implementing
  `HasDeviceStore` (`devices()` answers a `DeviceStore`); without it, the device grant answers
  `unsupported_grant_type` and `OAuthServer::devices()` throws a `LogicException`.
- **`Routes::register()` and `Routes::oauth()` add `POST /oauth/device_authorization`.** A project route at that path
  would clash.
- **`Request` has a new public property, `$csrfVerified`**, which `Route` sets when its CSRF check passed. A subclass
  of `Request` with a property of that name clashes.
- **`RateLimit::DEFAULTS` has `oauth_device`**, used only by the device flow's approval page.

# Upgrading to noirapi/framework 2.12

No code changes are needed. Check this if an app runs SQLite in the MariaDB dialect and its SQLite-only migrations
(`db.sqlite.migrations`, run through `execNative()`) use `json_extract()`, `json_valid()`, `json_type()`,
`json_array()`, `json_object()`, `json_quote()`, `json_set()`, `json_insert()`, `json_replace()` or `json_remove()`.
Those names now run SQLite's own functions, not MariaDB's (docs/sqlite-mariadb.md):

- **Triggers and views** now compute SQLite's answers. That's usually what their author meant (`json_extract()` of a
  string is `ab`, not `"ab"`).
- **An index on one of these expressions** was built with MariaDB's answers: run `REINDEX` once after upgrading.
- **`CHECK (json_valid(col))` on a column that may be NULL**: SQLite's `json_valid(NULL)` may be 0 (it is on SQLite 3.40),
  so a NULL now fails the check there. Write `CHECK (col IS NULL OR json_valid(col))`.

Queries written for MariaDB (the query builder, hand-written SQL) keep MariaDB's answers.

# Upgrading to noirapi/framework 2.10

No code changes are needed. Apps with an MCP server (or the authorization server) on `PdoStore` and MySQL/MariaDB
should widen the `resource` columns before tokens name several resources. A longer value doesn't fit `varchar(255)`
(use your prefix if `PdoStore` has another one):

```sql
ALTER TABLE `oauth_codes` MODIFY `resource` varchar(1000) NOT NULL COMMENT 'resource URLs, space-separated';
ALTER TABLE `oauth_grants` MODIFY `resource` varchar(1000) NOT NULL COMMENT 'resource URLs, space-separated';
```

SQLite doesn't enforce the length, so no change is needed there. Worth knowing:

- **`McpApplication` extends the new `OAuthApplication`**, which declares `oauth()`, `store()` and `account()`.
  Implementations don't change.
- **`Grant` has a trailing `$client`** (the app's client_id). A project's own `Store` can fill it in
  `grantByAccess()`, `grantByRefresh()` and `grants()`; without it, `$client` is `''`.
- **`Routes::register()` serves the protected resource metadata with one route**,
  `/.well-known/oauth-protected-resource[/{resource:.+}]`, instead of two. A project route under that prefix would
  clash.

# Upgrading to noirapi/framework 2.8

No code changes are needed, but to keep a known user's browser past the new per-e-mail limit, pass the
`KnownDevices::COOKIE` cookie to `PasswordProvider::verifyThrottled()` and call `KnownDevices::remember()` after a
successful sign-in (docs/auth.md). Worth knowing:

- **`login` now counts per IP and per e-mail from that IP**; the per-e-mail limit from everywhere is the new
  `login_email` (default 20 in 15 minutes). A `rate_limits.login` in the config keeps applying to `login`.
- **`Session::regenerate()` writes `_session_born`** into the session (the `session.max_age` clock); code that
  compares the whole `$_SESSION` sees one more key.
- Counters and blocks kept before the upgrade (keys `login:email:<address>`) are no longer read; they expire on their
  own.

# Upgrading to noirapi/framework 2.7

No code changes are needed. SQLite `pragmas`, `migrations` and `dialect` (docs/db.md) are new config keys, off
unless set: a SQLite database is plain SQLite until it says `dialect: mariadb` (docs/sqlite-mariadb.md). Worth
knowing:

- **`PdoRateLimitStore`'s table name** must be a plain SQL name (letters, digits, `_`); a schema-qualified name such
  as `db.rate_limits` now throws. Point the connection at that database instead.
- A subclass of `Noirapi\Lib\PDO\PDOStatement` that overrides `setFetchMode()` declares the return type `true`.

# Upgrading to noirapi/framework 2.6

No code changes are needed; 2.6 adds what desktop (sealed, prebuilt) builds need, all off unless used. Worth knowing:

- **Compiled templates are named differently** (template ids are now relative to the code root): the first request
  after deploying recompiles each template into `temp/` once. `vendor/bin/noirapi cache:clear` removes the old ones.
- **Every Latte engine comes from `Noirapi\Lib\View\LatteFactory`.** An app that builds its own `new Latte\Engine()`
  keeps working; to prebuild it, use `LatteFactory::basic()` instead, and put the app's Latte functions and
  extensions in `App\Lib\LatteSetup` (docs/prebuilt.md). Mail templates now have the framework's filters too.
- **`Model` connections are `Noirapi\Lib\PDO\Mysql` / `Sqlite`** (`Pdo\Mysql` / `Pdo\Sqlite` subclasses, made with
  `PDO::connect()`). Code that type-hints `Noirapi\Lib\PDO\PDO` for a `Model` connection should use `\PDO`.
- **SQLite transactions begin IMMEDIATE** on PHP 8.5: `beginTransaction()` takes the write lock at once, so a
  read-then-write inside a transaction cannot interleave with another writer.
- **A config string that is exactly `%env(NAME)%`** is replaced by the environment variable, and is an error when
  the variable is unset or empty.

# Upgrading to noirapi/framework 2.5

Only for apps with an MCP server (`Noirapi\Lib\Mcp`) on `PdoStore`: add the connection-data columns BEFORE
deploying 2.5 (`PdoStore` writes them; re-runnable, MariaDB / MySQL 8.0.29+):

```sql
ALTER TABLE `oauth_codes` ADD COLUMN IF NOT EXISTS `data` text DEFAULT NULL AFTER `resource`;
ALTER TABLE `oauth_grants` ADD COLUMN IF NOT EXISTS `data` text DEFAULT NULL AFTER `used_at`;
```

(Use your prefix if `PdoStore` has another one.) Existing rows read as no data. A project's own `Store`
implementation adds the trailing parameter `array $data = []` to `createGrant()` and keeps it on the grant.

# Upgrading to noirapi/framework 2.4

Only for apps with an MCP server (`Noirapi\Lib\Mcp`): `McpApplication::tools()` gains the connection.

```php
// 2.3
public function tools(object $account): ToolProvider
// 2.4
public function tools(object $account, \Noirapi\Lib\Mcp\OAuth\Grant $grant): ToolProvider
```

`$grant->scope` is what the account approved for this app; use it to leave tools out of a narrower scope.

# Upgrading to noirapi/framework 2.0

2.0 adds security features (all off until the config turns them on), named routes, CLI
commands and many fixes. Most apps update without code changes; check each item below.

## Required checks

1. **Behind Cloudflare or a load balancer?** Forwarding headers are now only believed from
   listed proxies. Cloudflare used to be trusted implicitly. Without this, `clientIp`,
   `dev_ips`, HTTPS detection and the `Secure` cookie flag all see the proxy instead of the
   visitor:

   ```neon
   trusted_proxies: [cloudflare]            # and/or your balancers: [10.0.0.0/8]
   ```

2. **`$request->uri` is no longer URL-decoded.** Code that compared it with decoded text (a
   path containing spaces or non-ASCII characters) must decode it itself, or use
   `$request->url_no_lang`, which is the decoded path. Route parameters are decoded once, as
   before; `%2520` in a URL now reaches the action as `%20`, not as a space.

3. **`dev: false` now means off.** A config with `dev: false` used to switch controllers into dev
   mode. Use `dev: true` or `dev_ips` to turn it on.

4. **`SudoMode` expires** after `auth.sudo_ttl` seconds (default 900). Elevations granted
   before the update count as expired. Apps that wrapped it with their own expiry (encode's
   `App\Lib\Security\Sudo`) can use `SudoMode` directly.

5. **Uploads are checked by content.** `FileUpload::allowedContentType()` compares with the MIME
   type `finfo` detects (needs `ext-fileinfo`), and `getContentType()` returns it. Use
   `getClientContentType()` for what the browser claimed.

6. **`{nonce}` prints `nonce="…"`** without a leading space; write `<script {nonce}>`.

7. `Utils::isDev()` and `Utils::getRealIp()` are deprecated: use `Config::isDev($request->clientIp)`
   and `$request->clientIp`.

8. **Submodule apps: new dependency.** The framework now requires `nikolaposa/rate-limit`
   (rate limiting, `verifyThrottled()`, magic-link `send()`) and `ext-fileinfo`. Composer
   installs a submodule's dependencies from the app's own `composer.json`, so add it there, then
   refresh the classmap for the new framework classes:

   ```bash
   composer require nikolaposa/rate-limit:^3.3
   composer dump-autoload
   ```

## Recommended

- Start sessions with `Session::start()` instead of `session_start()`, and call
  `Session::regenerate()` after login ([sessions](docs/sessions.md)).
- Turn on `csrf: true` after adding `{csrf}` to every POST form and the `X-CSRF-Token` header to
  AJAX calls; mark webhooks and token APIs `#[SkipCsrf]` ([security](docs/security.md#csrf-protection)).
- Add `security_headers: true`, then a CSP in report-only mode.
- Rate-limit logins with `PasswordProvider::verifyThrottled()` or `#[RateLimited]`.
- Run `vendor/bin/noirapi config:check`.

## Removed / changed internals

- `composer.json` of the app no longer needs `minimum-stability: beta` or a VCS repository for
  `noirapi/database`: 5.0.0 is on Packagist.
- `Controller::restMessage()` works (it passed an unknown named argument and always threw).
- Schema validators are stricter: `Numeric` / `Port` reject `12abc`, `Cidr` (single) accepts
  valid CIDRs and rejects invalid ones (it was inverted), dates reject impossible values.

---

# Upgrading to noirapi/framework 1.x (from the submodule era)

1.x is the first release published to Packagist as `noirapi/framework`, from
`github.com/noir-framework/framework` (the old `github.com/deba12/noirapi` is archived).
It keeps the git-submodule layout working and adds a Composer layout; both run the same
`Noirapi\Lib\Kernel`.

- [A. Keep the submodule, update to 1.x](#a-keep-the-submodule-update-to-1x): a few steps, no code changes required
- [B. Move to the Composer layout](#b-move-to-the-composer-layout): optional, per app, mostly automated with Rector

## What changed

| Change | Impact on a submodule app |
|---|---|
| **`noirapi/database` replaces `opis/database`** (`Lib/Model.php` now uses `Noirapi\Database\*`) | Required: swap the dependency (A.2). App code using `Opis\Database\*` keeps working through the aliases `noirapi/database` ships (deprecated, removed in noirapi/database 6.0); Rector renames it (A.4). |
| Kernel moved into `Noirapi\Lib\Kernel`; `kernel.php` / `include.php` are shims | None. `include.php` loads the class itself even before `composer dump-autoload`. |
| Kernel boots once per process | Including `kernel.php` / `include.php` twice no longer re-runs the bootstrap. |
| `Config::getRoot()` detection, `Config::setRoot()`, `Config::getFrameworkDir()` | None for the submodule layout. Replace hard-coded `getRoot() . '/noirapi/...'` paths with `getFrameworkDir() . '/...'`. |
| Bundled templates are loaded via `Config::getFrameworkDir()` | None. |
| New dirs `Rector/`, `tests/`, and `composer.json`, `bin/noirapi` | Your phpmd run over `noirapi/` now sees `Rector/` and `tests/` too (clean under the shared ruleset; exclude them if you like). Rector fixtures are `*.php.fixture` so phpmd skips them. |
| `TotpProvider` needs `robthree/twofactorauth` 2.x or 3.x | Already true since the local-QR-code change; apps still on 1.8 must upgrade to use TOTP. |

## A. Keep the submodule, update to 1.x

1. **Point the submodule at the new repository.** `deba12/noirapi` is archived and gets no updates:

   ```bash
   git submodule set-url noirapi git@github.com:noir-framework/framework.git
   git submodule sync noirapi
   git submodule update --remote noirapi
   ```

2. **Swap `opis/database` for `noirapi/database`** in the app's `composer.json`:

   ```json
   "require": {
       "noirapi/database": "^5.0"
   }
   ```

   Remove `opis/database` (and any `repositories` entry for the old fork). They must not be
   installed together: with the real Opis classes present, app type hints such as
   `Opis\Database\Database` stop resolving to the aliases and reject `Model::$db`
   (a `Noirapi\Database\Database`). `noirapi/database` 5.0.0 is on Packagist, so no
   `minimum-stability` or `repositories` entry is needed.

3. `composer update noirapi/database opis/database && composer dump-autoload`

4. **Optional: rename `Opis\Database` to `Noirapi\Database` with Rector.** This also applies
   noirapi/database's own rewrites (`BitMaskWhereRector`, `RawFunctionCallRector`):

   ```bash
   composer require --dev rector/rector
   ```

   ```php
   // rector.php
   use Rector\Config\RectorConfig;

   return RectorConfig::configure()
       ->withPaths([__DIR__ . '/app'])
       ->withSets([__DIR__ . '/noirapi/Rector/config/noirapi.php']);
   ```

   ```bash
   vendor/bin/rector process --dry-run   # review, then run without --dry-run
   ```

## B. Move to the Composer layout

Do part A first. Then:

1. **Require the framework:**

   ```bash
   composer require noirapi/framework
   ```

2. **Rewrite the entry points with Rector** while the submodule is still present:

   ```php
   // rector.php
   use Rector\Config\RectorConfig;

   return RectorConfig::configure()
       ->withPaths([__DIR__ . '/app', __DIR__ . '/htdocs'])
       ->withSets([
           __DIR__ . '/vendor/noirapi/framework/Rector/config/noirapi.php',
           __DIR__ . '/vendor/noirapi/framework/Rector/config/composer-layout.php',
       ]);
   ```

   `LegacyEntryPointRector` rewrites every `require <root> . '/noirapi/kernel.php'` to

   ```php
   require_once <root> . '/vendor/autoload.php';
   \Noirapi\Lib\Kernel::run(<root>);
   ```

   Run it with `--clear-cache`: a stale Rector cache can silently skip files.

   It also rewrites `.../noirapi/include.php` to `Kernel::boot(<root>)`, including forms such as
   `__DIR__ . '/../../noirapi/kernel.php'`. `Kernel::run()` keeps the old behaviour: CLI
   scripts that included `kernel.php` still only boot.

3. **Autoloading:** in `composer.json` change `"classmap": ["noirapi/", "app/"]` to
   `"classmap": ["app/"]`, then `composer dump-autoload`.

4. **Remove the submodule:**

   ```bash
   git submodule deinit -f noirapi
   git rm -f noirapi
   rm -rf .git/modules/noirapi
   ```

5. **Update the remaining references** Rector does not touch. Find them with
   `grep -rn "noirapi/" --exclude-dir=vendor --exclude-dir=node_modules .`:

   | Where | Before | After |
   |---|---|---|
   | scripts, docs, CLAUDE.md, skills | `noirapi/bin/dev-server start` | `vendor/bin/noirapi dev-server start` |
   | | `noirapi/bin/latte-lint app/views` | `vendor/bin/noirapi latte-lint app/views` |
   | | `php noirapi/bin/latte-check.php` | `vendor/bin/noirapi latte-check` |
   | `phpstan.neon` | `scanDirectories: [noirapi]` | remove (vendor is already scanned) |
   | `psalm.xml` | `<directory name="noirapi" />` in `ignoreFiles` and `extraFiles` | remove |
   | `composer.json` phpmd script | `app,noirapi` plus `*noirapi/...` excludes | `app` |
   | app code | `Config::getRoot() . '/noirapi/Templates'` | `Config::getFrameworkDir() . '/Templates'` |

   nginx / PHP-FPM needs no change: the web root is still `htdocs/` and the kernel still
   serves only requests routed to `/index.php`.
