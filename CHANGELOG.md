# Changelog

## 2.18.1 (2026-12-24)

- **PHP 8.6:** the session handlers have the `create_sid()` method that PHP 8.6 asks for with a deprecation notice and PHP 9
  requires. Sessions work as before on PHP 8.4 and 8.5. CI tests 8.6 too.
- **`Utils::array_diff_recursive()` finds every change.** It crashed when a value was an array on one side only, and took
  `null` for `0` or `''`, and `'1e3'` for `'1000'`. A number still equals the same number as a string (`5` and `'5'`).
- The `date_format` filter prints nothing for an empty or wrong date; it crashed the page.
- `Expect2::dateTime()`: `setDate()` and `setTime()` throw an `InvalidArgumentException` that names a wrong value. Some
  crashed with a `TypeError`, others moved to another date (`2024-02-31` became March 2).
- `noirapi crawl` goes on after an empty page.
- Tracy's session cookie is `Secure` on HTTPS.
- `composer.json` names the PHP extensions the code uses. The new required ones (`curl`, `filter`, `libxml`, `session`,
  `simplexml`) were needed by the dependencies or are part of PHP; `apcu`, `dom` and `sodium` are suggestions.

## 2.18.0 (2026-12-24)

A security review of the whole framework. UPGRADE.md lists what an app has to check. Apps with an OAuth or MCP server, with
`dialect: mariadb` on SQLite, with uploads, or behind a proxy should update soon.

Changed defaults:

- **Messages in links must be signed.** `?message=…&type=…` shows only when `MessageLink::url()` made the link, so nobody can
  put a text of their own on the site. `url_messages: any` brings the old behaviour back.
- **Cookies go to this host only**, not to its subdomains, unless `cookie_domain` is set. The old form is deleted from
  browsers whenever the cookie is set or cleared.

Sign-in and sessions:

- **Rate limits hold without APCu.** The counters then go to a SQLite file in `temp/`; they were kept in memory, which
  under PHP-FPM ends with each request. IPv6 clients count by their /64 network (`RateLimit::network()`).
- **`totp` allows 5 codes in 15 minutes** (was 5 a minute). Different spellings of one e-mail share the account's limit.
- **Sudo mode ends at the next sign-in** on the same session.
- **A session deleted while a request runs stays deleted**; the request's last write brought it back.
- **`MagicLinkProvider::throttle()`** counts a request before the user is looked up.
- `PasswordProvider` and `TotpProvider` refuse an account without a password or secret. Passwords and tokens are left out
  of stack traces.

OAuth and MCP:

- **`approve()` accepts only a POST from the site itself.**
- **A tool that `tools()` leaves out cannot be called** by its name either.
- `AuthorizationRequest::redirectHost()` gives the host the access goes to, for the consent page. Redirect addresses and
  client document hosts are checked more strictly, and control characters are taken out of app names.
- Requests are limited to 16 KB, and registrations to 60 an hour per address. Client ids are compared exactly.

Requests and answers:

- **`X-Forwarded-Host` is opt-in** (`trust_forwarded_host`, or a `trusted_hosts` list), and malformed hosts get a 400.
- **`dev: true` in a config that the host name chose** counts only for clients on the machine or its private network.
- `restMessage()` answers are sent as `application/json`. Exception messages are escaped in HTML answers. An error after
  `sendFile()` no longer carries the file. A path with control characters is a 404.
- CSV cells with a backslash before a quote stay whole; `withoutCsvFormulas()` keeps spreadsheets from running texts.
- `{topCss}`, `{bottomCss}`, `{topJs}` and `{bottomJs}` escape addresses, `json_prettify` its values. Views with a layout send
  `Vary`.
- Swoole: `$_SESSION` starts empty at each request, and an exception no longer ends the worker.

Data:

- **SQLite with `dialect: mariadb`:** `PDO::quote()` escapes backslashes as that dialect reads them, `5--1` is 6 as in
  MariaDB, and very deep JSON is refused.
- **`FileUpload::safeName()`** gives a random name to store a file under. `image/*` no longer includes SVG.
- **`Expect2::Recaptcha()` refuses a missing field** unless it is `nullable()` or `required(false)`; new: `hostname()` and
  `score()`. A fixed date or time no longer stands in for a wrong value.
- `Mail::getDebug()` leaves the login out. The crawler keeps cookies in memory.

Project: GitHub actions are pinned to commits, and Dependabot raises them. New guide: docs/uploads.md.

## 2.17.0 (2026-12-23)

- **Sign-in with GitHub and Google uses PKCE** (S256): a code stolen on its way back is worth nothing without the verifier
  in the session. A project's own `OAuthProvider` turns it on with `usesPkce()`.
- **An authorization code used twice ends the connection made from it** (MCP and OAuth server), when it comes with its PKCE
  verifier, as OAuth 2.1 asks. The second use was only refused. Connections from before the update are not affected.
- **`PasswordProvider` can renew old hashes:** `rehash:` gets a new hash after a correct password whose stored one has an
  older algorithm or cost.
- **Signed messages in links:** `MessageLink::url()` makes a link that shows a flash message on another domain. With
  `url_messages: signed` the unsigned `?message=…&type=…` no longer shows, with which any link could put its own text on the
  site. The default is unchanged.
- An OAuth callback or a `?message[]=` with a list where a text belongs no longer causes an error.

## 2.16.1 (2026-12-22)

Fixes from a review of the parts the 2.15.1 review left out.

Security:

- **`Expect2::Recaptcha()` accepted every token.** It looked whether Google's answer has a `success` field, and the answer
  to a refused token has one too: `false`. Any text in the field passed. A form that relies on it was not protected.

Fixes:

- `Expect2::Ip()`, `Url()`, `Json()` and `Recaptcha()` answered a TypeError (a 500) when a form sent the field as an array;
  they now report an invalid value. `Numeric()` and `Port` refuse a number too long for an integer instead of turning it
  into the largest one.
- SQLite as MariaDB (docs/sqlite-mariadb.md), all wrong answers without an error:
  - `?` placeholders in `INTERVAL ? DAY + ?` and in `GROUP_CONCAT()` with an `ORDER BY` or `SEPARATOR` got each other's
    values, as the rewritten SQL had them in another order;
  - with two databases open, `SUM()` of the same query took the first one's DECIMAL scale;
  - `SUM()` and `AVG()` of a column with many decimals (`DECIMAL(30,18)`) lost them all;
  - `JSON_CONTAINS('["1"]', '1')` was true: a text equalled the number it looks like;
  - `LIKE` matched a text with a line end after it, and could miss a match in a long text;
  - a text as an interval (every PDO placeholder is one) was rounded where MariaDB cuts it off: `INTERVAL '1.5' DAY` is
    one day. A text without a number is 0, not NULL, and seconds, `ADDTIME()`, `SEC_TO_TIME()`, `MAKETIME()` and
    `FROM_UNIXTIME()` give a text's fraction all 6 digits;
  - `STR_TO_DATE()` gave NULL for a text longer or shorter than its format (`'2026-01-05 10:20'` with `%Y-%m-%d`). `%D`
    and `%j` work, and `%Y` reads two digits as a short year;
  - `UNIX_TIMESTAMP()` and `FROM_UNIXTIME()` answered past 2106-02-07 06:28:15 UTC, where MariaDB has NULL;
  - JSON: `$[0]` of anything but an array is the value itself; `JSON_EXTRACT()` with several paths lists the values in the
    document's order; `JSON_CONTAINS()` is 0, not NULL, when nothing is at the path, and `{}` no longer equals `[]`;
    `JSON_ARRAY_APPEND()` at a missing path and `JSON_REMOVE(doc, '$')` give NULL;
  - `FROM_UNIXTIME(1.9999999)` was `…01.100000`; digits past the sixth are cut off;
  - `UPPER('ß')` stays `ß`.
- `SUM(x) OVER (…)` and the other aggregates as window functions work in that dialect; they were an error.
- `latte-check` looked only one folder deep under `app/views`, so templates below that were never checked. **With
  `--strict` an app may now see findings in them.**
- `latte-check` no longer warns about correct templates: `{varType}` with spaces or braces (`array<string, int>`,
  `array{id: int}`), `{foreach $a as [$x, $y]}`, `{do $x = 1}`, `{include '_row.latte', item: $x}`, `{include file …}` and
  `../` paths, `display($data)` with a variable or a spread, `addParam()` in the controller itself, and
  `setTemplate('name', 'other')`.
- `noirapi crawl` follows `?page=2` and `../` links to the right page.

## 2.16.0 (2026-12-22)

- **A reused refresh token ends its connection.** When a refresh token that was already replaced came back, it was
  refused, and whoever held the current one went on: a thief who refreshed first kept the access. The connection now
  ends for both, as OAuth 2.1 asks. Within 30 s of the refresh the old token is only refused, because an app may refresh
  twice at once. Refresh tokens now start the same for the life of a connection and so do their stored hashes
  (`RefreshToken`), so any older token is recognised without a new column, and tokens from before keep working. A
  project's own `Store` can implement `EndsReused`.
- **Expired connections are deleted** when a new one is made. They went only when their account opened its list. New
  index `refresh_expires` on `oauth_grants` (UPGRADE.md).
- **`TotpProvider::verifyOnce()` accepts each code once.** It answers the code's time step for the app to store, and refuses
  codes of that step or older. `verify()` and `verifyThrottled()` are unchanged.
- **The Tracy panels escape what they show.** Queries, cURL requests and answers, session values, and the URL panel's
  referer were printed as HTML, so data from outside could run a script in a developer's browser.

## 2.15.1 (2026-12-22)

Fixes from a review of the framework. Some change what an app sees: read UPGRADE.md first.

Security:

- **The `mysql`, `sqlite` and `memcached` session drivers no longer adopt an ID the visitor made up.**
  `session.use_strict_mode` works only with a handler that can say whether an ID exists, and theirs could not, so a
  session ID planted in a browser stayed valid (session fixation) until `Session::regenerate()`.
- **`{title}` escapes the title.** It was printed as it is, so a title with user data in it was an XSS hole.
- **`trusted_hosts` and `Request::publicUrl()`.** The auth guide built sign-in links from `baseUrl()`, that is from the
  client's `Host` header, so a mailed link could lead to another host. `publicUrl()` answers the config's
  `public_url`, and with `trusted_hosts` a request for a host not listed gets a 400.
- **`referer()` cannot lead to another host.** From a page at `https://app//other.example/` it answered
  `//other.example/`, which a browser reads as a URL. The address kept for after the sign-in had the same flaw.

Fixes:

- `Config::get('a.b')` answered the top-level `b` when section `a` was missing, and the default for a `false` or `0`.
- `Controller::message()` never translated: it passed the arguments as one array and hid the error.
- `new Model($driver, $params)` got the connection already open for that driver, whatever `$params` said.
- `#[RateLimited]` on a controller was ignored for the actions it inherits.
- `#[AutoWire]` with an int-backed enum was a TypeError.
- `Response::setBody()` refused a text that is also a function's name (`date`, `End`); an empty CSV was a TypeError;
  the built-in XML writer failed on numbers and lists and lost a text with `&`.
- `MagicLinkProvider` reported a mail that was not sent as sent. It now throws.
- A refused CSRF check or an `#[AutoWire]` miss redirected without the visitor's language, and `forward()` put the
  prefix before a path that had it. New: `Controller::refererLocation()`.
- The language redirect went round without end when neither `default_language` nor `en` was a configured language.
- `View::templateExists()` looks where `setTemplate()` does (`userProfile/`, `$template_dir_prefix`), and
  `View::addUrlVar()` always encodes the value.
- A title or message with `%s` in it and no arguments was an ArgumentCountError.

## 2.15.0 (2026-12-16)

- **The Tracy panels' logs no longer grow without end.** Every query (`exec()`, `query()`, prepared statements) and
  every `Helpers\Curl` request was kept in memory for the PDO and Curl panels, in every mode and with no limit,
  though the panels show only in development mode at the end of a request. A request did not notice; a process that
  runs for days did: a CLI daemon polling the database twice a second held about 700 bytes per query and reached
  2 GB in 16 days. `Noirapi\Lib\Tracy\DebugLog` now decides: `Kernel::boot()` sets `DebugLog::$enabled` to Tracy's
  development mode, so in production and in error-capture mode nothing is logged (and a prepared statement no
  longer builds its logged SQL), and while enabled a log keeps the newest `DebugLog::$limit` entries (1000; cut
  back once it reaches twice that). `clearLog()` forgets a connection's queries. `LoggedPdo::addLog()` is now
  `@psalm-impure`.

## 2.14.0 (2026-12-04)

- **`OAuthResult::$emailVerified`: whether the provider has verified the address.** Google's userinfo answers with
  `verified_email` (`email_verified` in OpenID Connect), but `GoogleProvider` dropped it, so an app had to take
  every Google address as proven. The result now carries `emailVerified`: from Google, either field name (a
  boolean, or the string `"true"` of older ID tokens), false when absent; from GitHub, true when the address is the
  verified primary one read from the account's addresses, false for the profile's public email, which carries no
  flag. It defaults to false for other providers and survives `withTokens()`. Check it before treating the address
  as proof that the user owns it (docs/auth.md).

## 2.13.1 (2026-12-04)

- **`{message}` passes the page's CSP nonce to the flash message.** The partial got only `$message`, so `{nonce}`
  in it printed nothing, and with a nonce CSP enforced (`csp_report_only: false`) the browser blocked the built-in
  partial's `<script>` (the auto-hide timeout) and any inline `<script>` or `<style>` in an app's own
  `message.latte`. Report-only mode only logged it. The partial now gets `$nonce` too, and the built-in one tags
  its `<script>` with `{nonce}`.
- **`referer()` compares the port as well as the host.** It compared the referer's host (no port) with `HTTP_HOST`
  (with the port), so on a non-default port (a dev server on `:8000`) no referer matched, and a redirect back after
  a POST went to `/`. Both sides are now split into host and port; a missing port is the scheme's default, hosts
  compare case-insensitively, and the request's host is `Request::$hostname` (which honours `X-Forwarded-Host`
  from trusted proxies). A referer on the same host but another port is now a foreign one: `/`, or with
  `referer(false)` the full URL, which now keeps its port.

## 2.13.0 (2026-12-01)

- **A desktop app signs in to its hosted service: `Noirapi\Lib\SignIn`** (docs/sign-in.md). Config `sign_in.flow`
  chooses the way. `browser` (the default): `BrowserSignIn::start()` answers with the desktop shell's
  `X-Noirapi-Sign-In` headers (authorization URL with `state` and a PKCE S256 challenge), the shell opens the system
  browser and brings the answer back, and `finish()` checks `state` and exchanges the code with the verifier and the
  shell's loopback `redirect_uri`. `device` (RFC 8628): `DeviceSignIn::start()` gets the code to show, `poll()` asks
  for the tokens at the server's interval (5 s more on `slow_down`). `TokenStore` keeps the tokens in the app's data,
  sealed with sodium under a key from `app_secret_key`; `TokenRefresh` renews them.
- **OAuth: devices sign in with a code (the device flow, RFC 8628;** docs/oauth.md, "Devices that sign in with a
  code"). A desktop app built on the noirapi desktop shell, a TV app or a command-line tool can now sign in without a
  loopback redirect: it asks `POST /oauth/device_authorization` for a device code and a user code (8 letters of the
  RFC's 20 consonants, `XXXX-XXXX`, 600 seconds at most), shows the code and the project's page, and polls the token
  endpoint with `grant_type=urn:ietf:params:oauth:grant-type:device_code` (`authorization_pending`, `slow_down`,
  `expired_token`, `access_denied`). The tokens are those of the code flow: same lifetimes, resources, refresh
  rotation and account check, one use per device code. The project's page (`OAuthConfig::$devicePath`, behind its
  sign-in) finds the request with `OAuthServer::devices()->pending()`, shows the app's name and the device's IP
  address and request time, and answers with `approve()` or `deny()`, which only take a POST with the framework's CSRF
  token; code lookups are rate limited per IP (`oauth_device`, 10 per 10 minutes by default). Off by default: it
  needs `devicePath` and `device: true` on a first-party client, and is advertised in the server metadata only then.
  Codes are stored as hashes in the new `oauth_devices` table (`PdoStore::devices()`); a project's own `Store` offers
  the flow by implementing `HasDeviceStore`. `Request::$csrfVerified` tells that `Route` has checked a request's CSRF
  token. Upgrading: see UPGRADE.md.
- **Inside the desktop shell, Tracy logs into the shell's `php.log`.** An app on the noirapi desktop shell had two
  logs side by side: the shell's `logs/php.log` (each request, PHP's own messages) and Tracy's files (`exception.log`,
  `error.log`, `warning.log`, an `exception-*.html` for each exception). When PHP runs in the shell
  (`PHP_SAPI` is `noirapi-shell`), `Kernel` now gives Tracy a `ShellLogger`, which sends every entry to PHP's own log
  (`error_log()`), so the app's exceptions, warnings and notices sit in `php.log` between the requests they belong
  to; an exception keeps its stack trace, and nothing is e-mailed. Tracy's bar and error pages are unchanged, and
  so is every other server. Tracy's session storage choice moved from `Kernel` to `TracyFileSession::forThisApp()`.

## 2.12.1 (2026-12-01)

- **The route and ACL caches are written under a temporary name of their own.** Both were written to
  `<file>.<pid>.tmp`, then renamed into place. The request threads of one process (a desktop app's embedded PHP,
  FrankenPHP) share a pid, so two threads rebuilding the cache at once wrote the same temporary file, and one could
  rename the other's half-written file into place: a broken `routes.php` that every request then included. The name
  is random now, and a temporary file whose rename failed is removed.

## 2.12.0 (2026-12-01)

- **SQLite (MariaDB dialect): SQLite's own JSON functions are no longer replaced** (docs/sqlite-mariadb.md). MariaDB's
  JSON functions are registered under private names (`MARIADB_JSON_EXTRACT`, …), and the rewriter calls them under
  those names. SQL that is not rewritten (SQLite-only migrations through `execNative()`, and the triggers, views, CHECKs
  and indexes they store) gets SQLite's own `json_extract()`, `json_valid()`, `json_type()`, `json_array()`,
  `json_object()`, `json_quote()`, `json_set()`, `json_insert()`, `json_replace()` and `json_remove()` again. Before
  this, a native trigger's `json_extract(doc, '$.id')` gave MariaDB's `"ab"` (with the quotes), not SQLite's `ab`.
  JSON names SQLite lacks (`JSON_VALUE`, …) are still registered under their own names too. `LOWER`, `UPPER`, `LENGTH`,
  `SUBSTR`, `INSTR`, `HEX`, `FORMAT` and `LIKE` still replace SQLite's on the whole connection, as now documented.
  Upgrading: see UPGRADE.md.

## 2.11.1 (2026-11-30)

- An exception from an action whose response is a download (PDF, CSV, ZIP, an image, anything but HTML, JSON, XML
  or text/plain) goes to Tracy like one from a page: Tracy's page in dev mode, its production page or
  `errorTemplate` otherwise. It used to be logged and answered with an empty 500, so even dev mode hid it. The
  headers the action had set (`Content-Disposition`, the file to send) are dropped, as nothing was sent yet. JSON,
  XML and text/plain responses still get a logged 500 in their own format.

## 2.11.0 (2026-11-30)

**First-party clients** (docs/oauth.md, "The project's own desktop app"): `OAuthConfig::$clients` names the project's
own apps as `FirstPartyClient`s, so they sign in without registering. Such an app is a desktop app using the system
browser, PKCE and a loopback redirect (RFC 8252).

- Redirect URIs are `http://127.0.0.1/<path>` or `http://[::1]/<path>`. Any port is accepted at sign-in; `localhost`
  is not.
- Each app may be limited to some resources and scopes and have its own `accessTtl` / `refreshTtl`.
- `AuthorizationRequest::$firstParty` lets the consent page ask for one click.
- The app's row in `oauth_clients` is written on its first sign-in. No schema change.

**`NOIRAPI_RELEASE=1` locks production mode** (docs/config.md): with that environment variable, `DevMode::enabled()`
(and so `Config::isDev()`, the Tracy bar, detailed errors and the dev panels) is off whatever `dev` and `dev_ips` say.
The desktop shell sets it in its release builds, where every request comes from `127.0.0.1`: a `dev_ips` entry left in
a shipped config would otherwise show the user Tracy's error pages. Errors are still logged to `logs/` as in any
production mode. `DevMode::isRelease()` tells it.

## 2.10.0 (2026-11-29)

**OAuth for a project's own API, with or without MCP** (docs/oauth.md). The MCP server's OAuth 2.1 authorization
server now issues tokens for the project's API routes too:

- `OAuthConfig::$resources` names more resources besides the MCP endpoint (`['api' => '/api']`). A request may ask
  for several resources (RFC 8707: `resource` repeated, read with `Authorization::query()`). The grant keeps them
  space-separated in `Grant::$resource`; `resources()` and `isFor()` read them.
- Each resource has its own RFC 9728 metadata at `/.well-known/oauth-protected-resource/<path>`. `mcpPath: ''`
  means a server without an MCP endpoint.
- `OAuthServer::bearer($request, 'api', ...$scopes)` guards an API route. It answers a `Bearer` (the grant and the
  account), or throws `BearerError`: 401 `invalid_token` or 403 `insufficient_scope`, with the RFC 6750
  `WWW-Authenticate` challenge.
- `OAuthApplication` (which `McpApplication` now extends) and `Routes::oauth()` serve the authorization server
  without MCP. `OAuthServer` holds the application (`use()`, config `oauth.application`, else the MCP server's).
  `Mcp::authorization()`, `tokens()` and `registration()` delegate to it.
- `Grant::$client` is the app's client_id (filled by `grantByAccess()`, `grantByRefresh()` and `grants()`).
- `Tokens::authenticate()` takes an optional resource URL, which defaults to the MCP endpoint.
- `RestException::withHeader()`: `Route` sends a `RestException`'s headers with its JSON.
- The schema's `resource` columns are `varchar(1000)`.

**Fix:** `SQLiteSessionHandler` closes its SELECT before deleting an expired session. Before, the open read kept
its snapshot, and when another request wrote between the two, the DELETE failed at once with "database is locked",
whatever `busy_timeout` said (seen with WAL and several PHP threads in a desktop app).

**Fix:** the MariaDB dialect's JSON functions on SQLite read long strings. The string regex in `JsonParser` ran out
of PCRE's JIT stack on strings over about 8 KB, and the parser took the engine error for "not JSON". So
`JSON_VALID()` answered 0 for valid JSON, and `CHECK (json_valid(col))` refused it. Strings are now scanned with
`strcspn`. The document's UTF-8 is checked once, and a regex engine error on a number throws instead of reading as
invalid.

## 2.9.0 (2026-11-28)

**`LaunchLock`: a desktop app asks for the password after a restart.** The noirapi desktop shell gives every start of
the app a random id (`NOIRAPI_LAUNCH_ID`); `Noirapi\Lib\Session\LaunchLock::observe()` tells the first request a
session makes after a restart, so an app that stays signed in can `lock()` the session then, show an unlock page and
`unlock()` it once the password is right (docs/sessions.md). Opt-in, called by the app; without a launch id (hosted,
`php -S`) nothing locks.

**SQLite with `dialect: mariadb`: SQLite's own `INSERT OR IGNORE` passes through.** The MariaDB rewriter turned
`INSERT OR IGNORE INTO …` (written by the PDO rate-limit store) into `INSERT INTO OR IGNORE INTO …`, so every sign-in on
such a connection failed with a syntax error. Statements with `OR` after the verb are already SQLite and are left as
they are.

`PDOStatement::fetchObject()` names its second parameter `$constructorArgs`, as PHP does (Psalm 7.23).

## 2.8.0 (2026-11-28)

**`send_file`: the server sends `Response::sendFile()` files.** With config `send_file` (`header`, optional `root` and
`prefix`) the Kernel answers with `X-Accel-Redirect`, `X-Sendfile` or the desktop shell's `X-Noirapi-File` and no body,
instead of `readfile()`; files outside `root` still go through PHP (`Noirapi\Lib\SendFile`, docs/config.md).

**Sign-in limits no longer let a stranger lock an account out.** `PasswordProvider::verifyThrottled()` limited every
e-mail strictly from all addresses together, so anyone who knew an e-mail could keep its owner out with ten wrong
passwords a minute.

- `login` (strict, blocks) now counts per client IP and per e-mail **from that IP**.
- New built-in `login_email` limit (20 in 15 minutes, no block) per e-mail from every IP together.
- New `Noirapi\Auth\KnownDevices` (OWASP "device cookies"): `remember()` after a successful sign-in adds a signed token
  for the e-mail to the browser's `noir_device` cookie; `verifyThrottled()` takes it as an optional fourth argument
  and lets a known browser past `login_email`.
- The limit keys hold SHA-256 hashes instead of e-mail addresses (they fit the PDO store's `VARCHAR(191)` too).

**Unknown e-mails cost as much as known ones.** `PasswordProvider` checked an unknown e-mail's password against a cost-10
hash while `password_hash()` makes cost 12 on PHP 8.4, so the response time told which e-mails had accounts. Its
dummy is now `PasswordProvider::DUMMY_HASH` (cost 12), or the constructor's new `$dummyHash`.

**`session.max_age`**: an absolute limit on a session's life, counted from the last `Session::regenerate()` (the
sign-in), however busy the session is (`Noirapi\Lib\Session\SessionAge`, docs/sessions.md). Off unless set.

## 2.7.0 (2026-11-27)

**SQLite for desktop apps: pragmas, schema migrations and a MariaDB dialect**, all opt-in per database in config, so
existing SQLite databases are untouched.

- **`pragmas`** on a SQLite `db` driver or on `session` (driver sqlite), e.g. `{foreign_keys: on, busy_timeout: 5000,
  journal_mode: wal}`, run on every new connection (`Noirapi\Lib\Db\SqliteSetup`). SQLite leaves foreign keys off
  unless each connection asks, so without `foreign_keys: on` an `ON DELETE CASCADE` does nothing.
- **`migrations`** on a SQLite `db` driver (a folder under the code root, e.g. `sql/sqlite`): the first connection of
  a request that finds files pending applies them.
- **`Noirapi\Lib\Db\Migrator`**: applies the numbered `.sql` files of a folder (`001_users.sql`, `002-orders.sql`)
  that a database has not had, records them in `schema_migrations` (filename, applied_at), and reads the folder with
  `scandir()` so it works inside a phar. On SQLite one `BEGIN IMMEDIATE` transaction covers the run (a second process
  waits, then finds nothing to do; a failing file changes nothing). On MySQL/MariaDB each file is one multi-statement
  query whose results are all read, so an error in any statement is reported; DDL commits implicitly there.

**SQLite that speaks MariaDB** (`dialect: mariadb` on a SQLite `db` driver, or `Connector::open(…, 'mariadb')`;
docs/sqlite-mariadb.md). Off by default: a connection without it is plain SQLite, as before.

- MariaDB's date, string, logic, pattern, hash, JSON and `GROUP_CONCAT` functions as SQLite functions, and MariaDB
  syntax rewritten before SQLite sees it (`INTERVAL`, `CURRENT_*`, string literals and `"…"`, `||`/`&&`/`<=>`,
  `FOR UPDATE`, `COLLATE`, `INSERT IGNORE`, `ON DUPLICATE KEY UPDATE`, `INSERT … SET`). Every answer is checked
  against MariaDB 11 (`tests/Db/MariaDb/`).
- `DECIMAL(p,s)` columns come back as text with their scale (`'50.00'`), and `SUM`/`AVG` over them are exact.
- The query builder writes MySQL SQL on these connections (`Noirapi\Lib\Db\MariaDb\Connection`).
- Queries only: the schema (`CREATE`/`ALTER TABLE`) is not translated, so an app keeps SQLite migrations of its own.
  Known differences (Unicode `=` on text, arithmetic, `rowCount()`) are listed in the doc.

Also:

- **`PdoRateLimitStore` checks its table name**: letters, digits and `_` only, else `InvalidArgumentException`
  (it is written into the queries).
- `Noirapi\Lib\PDO\PDOStatement::setFetchMode()` returns `true` (PHP's own signature); `fetch()`, `fetchAll()`,
  `fetchColumn()` and `fetchObject()` are overridden for the MariaDB dialect's DECIMAL columns and behave as PHP's
  everywhere else.

## 2.6.0 (2026-11-27)

**Desktop app compatibility.** From this version a noirapi app can also ship as a desktop app, the same code as
the hosted one: a native shell (Tauri or similar) starts PHP's built-in server on `127.0.0.1` and shows it in a
webview. The code can run read-only, sealed in a signed phar (`NOIRAPI_ROOT=phar://…` or the phar's own directory),
and prebuilt (`noirapi prebuild`): nothing is compiled or cached at runtime. Everything the app writes goes to a
separate writable root (`NOIRAPI_DATA`), SQLite works with Windows paths and takes its write lock at the start of a
transaction, and per-install secrets come from the environment (`%env(NAME)%`). See the README's "Desktop apps"
and docs/prebuilt.md. Nothing changes for an app that does not use these.

- **Prebuilt (sealed) apps** (`noirapi prebuild <config>`, `Noirapi\Lib\Prebuilt`, docs/prebuilt.md): the config,
  routes, ACLs, translations and compiled Latte templates are written into `<root>/prebuilt/` at build time. When
  that folder exists, the framework reads them from there and writes no cache at runtime, so the code can run from a
  signed phar or another read-only place. Without it nothing changes. App hooks: `App\Lib\LatteSetup`
  (`Noirapi\Interfaces\LatteSetup`: the app's Latte functions and extensions, for requests and the build) and
  `App\Lib\Prebuild` (`Noirapi\Interfaces\Prebuild`: warms the app's other cached builders).
- **Every Latte engine comes from `Noirapi\Lib\View\LatteFactory`** (`view()`, `basic()`), and is a
  `Noirapi\Lib\View\LatteEngine`. `View`, `Helpers\Template` and `Helpers\Mail` use it; mail templates now have the
  framework's filters too. **Template ids are relative to the code root** (`LatteLoader::getUniqueId()`), so the
  compiled class names change once: the first request after the update recompiles into `temp/`.
- **`{message}`, `{pager}` and `{breadcrumbs}` build the bundled template's path at runtime** instead of writing the
  build machine's absolute path into the compiled template.
- **`%env(NAME)%` config values** come from the environment (`Noirapi\Lib\ConfigEnv`); an unset or empty variable is a
  `ConfigException`. The NEON JSON cache moved into `Noirapi\Lib\ConfigCache` (same behaviour).
- **A writable root apart from the code root** (`Noirapi\Lib\WritableRoot`, env `NOIRAPI_DATA`, `WritableRoot::pin()`):
  `Config::getTemp()`, `getLogs()`, relative SQLite paths (`db`, session `dsn`) and an `app/config/<name>.neon` that
  overrides the code root's live there. It defaults to the code root, so nothing changes unless it is set. With it,
  the code can run from a read-only place such as a phar (`NOIRAPI_ROOT=phar://…/app.phar`).
- **MySQL and SQLite connections are the driver subclasses.** `Model` opens them with `Connector::open()`, which
  calls `PDO::connect()`: a MySQL connection is a `Noirapi\Lib\PDO\Mysql` (a `Pdo\Mysql`), a SQLite one a
  `Noirapi\Lib\PDO\Sqlite` (a `Pdo\Sqlite`), both still logging to the Tracy panel. Apps can now use the driver API
  without the methods and constants PHP 8.5 deprecates, e.g. `Pdo\Sqlite::createFunction()` instead of
  `PDO::sqliteCreateFunction()`. Other drivers keep the generic `Noirapi\Lib\PDO\PDO`. Code that type-hints
  `Noirapi\Lib\PDO\PDO` for a `Model` connection should use `\PDO` (or `\PDO&LoggedPdo`).
- **SQLite transactions begin IMMEDIATE** (PHP 8.5+, `Pdo\Sqlite::ATTR_TRANSACTION_MODE`): `beginTransaction()` takes
  the write lock at once, so a read-then-write in a transaction (a counter, a row "lock") cannot interleave with
  another writer. On PHP 8.4 they stay DEFERRED.
- **SQLite paths on Windows.** A `db.<sqlite>.dsn` or session `dsn` like `C:\Users\…\app.sqlite` (or `C:/…`,
  `\\server\share\…`) is absolute; it used to be put under `data/` because only a leading `/` counted.
  `Utils::isAbsolutePath()` decides it.
- **`bin/router.php` writes its request log to `php://stderr`.** The `STDERR` constant does not exist under
  `php -S`, so every request ended in a 500 once the shutdown function ran.

## 2.5.0 (2026-11-24)

- **MCP consent pages can attach data to a connection.** `Authorization::approve($request, $subject, ?string
  $scope = null, array $data = [])`: what the page lets the user choose for this connection (e.g. which companies it
  may change; JSON-serialisable, at most `Authorization::MAX_DATA` = 4 KB as JSON, else `InvalidArgumentException`).
  It travels with the code into the connection and stays there across refresh-token rotation:
  `McpApplication::tools($account, $grant)` reads it as `$grant->data`, and `Store::grants()` lists it. It is per
  connection, so two connections from the same app and account can differ, and it never reaches the app. Existing
  connections read `[]`.
- **schema: `oauth_codes.data` and `oauth_grants.data`** (nullable JSON text). `PdoStore` writes the columns, so add
  them before deploying 2.5 (UPGRADE.md; `schema.mysql.sql` has the ALTER statements).
- **interface: `Store::createGrant()` gains a trailing `array $data = []`**, and the code arrays of `addCode()` /
  `takeCode()` an optional `data` key. `PdoStore` and `MemoryStore` have both; a project's own Store adds the
  parameter.

## 2.4.1 (2026-11-23)

- **MCP consent pages can grant a narrower scope safely.** `Authorization::approve($request, $subject, ?string
  $scope)` takes the scope the user chose ("read only") and refuses one that isn't within the requested scope
  (`OAuthError` `invalid_scope`). `OAuthConfig::$impliedScopes` declares which scopes include which (e.g.
  `['statements' => ['statements:read']]`), so an app that asked only for `statements` can be granted
  `statements:read`. `OAuthConfig::narrows()` is the check. Backward compatible: without `$scope` nothing changes.

## 2.4.0 (2026-11-23)

- **behaviour (MCP): `McpApplication::tools()` receives the connection.** The signature is now
  `tools(object $account, Grant $grant)`. `$grant->scope` is what the account approved for this app (space-separated
  `OAuthConfig::$scopes`), so a read-only scope can leave the changing tools out. `$grant` also carries `clientName`,
  `id` and `subject`. Before, the provider saw only the account, so a project had to encode the scope into the
  account id. Projects update the method signature (UPGRADE.md).
- docs/mcp.md: a cached route dispatcher (`Mcp::use()` in `App\Route`'s constructor, or `mcp.application`), and
  what route tests must allow for (an array of methods on `/mcp`; 405 on GET/DELETE before any sign-in).

## 2.3.1 (2026-11-23)

CI green again under Psalm 7.16 (CI resolves the newest Psalm 7; 2.3.0's run failed on code older than the release).

- **`Config::environment()`** reads an environment variable the operator sets (`NOIRAPI_ROOT`,
  `NOIRAPI_ERROR_CAPTURE`): host configuration, not request input. Psalm 7.16 now taints `getenv()`, so every path
  built on the app root was reported as tainted (file, include, SSRF and URL findings). The root detection and Tracy's
  error capture directory read their variables through it.
- `Utils::is_tty()` is annotated impure (it reads the terminal state).
- No behaviour change: `Route`'s request log writes the referer the same way, without a redundant condition.

## 2.3.0 (2026-11-23)

- **MCP server module (`Noirapi\Lib\Mcp`, [docs/mcp.md](docs/mcp.md)).** A project implements
  `McpApplication` (its tools, its account check, its consent page) and registers the routes with one call; the
  framework serves the rest.
  - Protocol: Model Context Protocol over stateless Streamable HTTP, in every supported revision on one URL.
    2026-07-28 brings `server/discover`, per-request `_meta`, the `Mcp-Method`/`Mcp-Name` headers,
    `resultType`, cache hints and the new error codes; 2025-11-25, 2025-06-18 and 2025-03-26 keep `initialize`
    and `ping`.
  - Sign-in: OAuth 2.1 with PKCE, with RFC 9728/8414 metadata, `iss` (RFC 9207), dynamic registration (RFC 7591),
    Client ID Metadata Documents (fetched SSRF-safe), rotating refresh tokens, RFC 7009 revocation and RFC 8707
    audience binding.
  - Request checks: Origin, and the rate limits `mcp`, `oauth_register` and `oauth_token`.
  - Storage: `PdoStore` (`Lib/Mcp/OAuth/schema.mysql.sql`) and `MemoryStore`.
- **`Noirapi\Lib\Http\PublicAddress`**: whether an address is on the public internet (private, loopback,
  link-local, CGNAT, multicast and reserved ranges are not, IPv4 and IPv6, mapped and NAT64 included), and a
  resolver, for servers that fetch URLs others give them.

## 2.2.0 (2026-11-17)

Bugs found while migrating an app to 2.1.6. Two of them change defaults (marked **behaviour**).

- **`PDO::query()` without a fetch mode threw a `ValueError`.** The wrapper's default was the constant
  `PDO::ATTR_DEFAULT_FETCH_MODE` (an attribute id, 19), which `\PDO::query()` rejects as a fetch mode. Without
  a mode it now calls `\PDO::query($sql)`, so the connection's default fetch mode applies, as with plain PDO.
- **`#[LazyModel]` properties crashed with `Call to a member function newInstance() on null`.**
  `SmartObject::__get()` tested `getAttributes($class) !== null`, which is always true, so it used the first
  attribute class it knew of (whatever came first in the Composer classmap) and read `[0]` of an empty array.
  The trait now records, per property, the attribute that marks it. It also no longer scans the Composer
  classmap on every construction (that appended the attribute class list to a static array each time); an
  attribute counts as a lazy loader when it is in `Noirapi\Lib\Attributes\` or `App\Lib\Attributes\`, as
  before. `#[LazyModel]` stays deprecated.
- **behaviour: `#[NotFound]` and AutoWire's not-found redirect default to 302 (was 301).** Browsers cache a
  301, so once a record was missing, the URL kept redirecting after the record came back. Pass
  `#[NotFound('...', 301)]` to keep a permanent redirect.
- **behaviour: `LoginException` without a redirect code redirects with 302.** The default code 0 was sent as
  the status (PHP turned the `Location` header into a 302 only by accident); any code other than 403 or a
  redirect code (301, 302, 303, 307, 308) is now a 302. On the error-page path (`App\Controllers\Errors`)
  a `LoginException` with 302 used to give a 403 whose body was the URL; both paths now share the same
  handling (403 = `{"forward": url}` JSON, otherwise a redirect).
- **`SchemaHelper::message()` no longer modifies the exception.** It `array_shift()`ed the paths of the
  exception's message objects, so a second call on the same exception (or `Message::fromSchema()` after it)
  returned `_default`.
- **`cache:clear` also deletes `temp/route*.cache`**, the FastRoute `cachedDispatcher` files apps keep there;
  a stale one kept serving deleted routes.
- **Rate limits that silently do nothing are logged.** With `rate_limiter.storage` unset and no apcu, the
  limiter falls back to process memory, which enforces nothing under PHP-FPM. That fallback now logs a Tracy
  warning outside the CLI.

## 2.1.6 (2026-11-12)

- **`latte-check` no longer reports closure, arrow function and `{define}` parameters as undeclared
  variables.** `fn($d) => $d->active` and `function ($x) use ($y) {...}` used to produce
  `Variable $d used but not declared`; so did every variable of a `{define block, string $a, $b}`
  and of a `{define block}` whose `{include block, name: value}` passes it as a named argument
  (Latte makes those variables inside a block without declared parameters). They are scoped to their
  own body: a template variable with the same name is still tracked outside it, so a `{varType}`
  declaration is not reported as unused just because a block shadows it. Classes
  `Lib/LatteLint/BlockScopes` and `VarUsageCollector`.

## 2.1.5 (2026-11-12)

- **Psalm passes with `ext-memcached` installed too.** CI has the extension, so Psalm analysed the
  `Memcached` calls in `MemcachedBackend`, `MemcachedBlockStore` and `MemcachedSessionHandler` and
  rejected the purity annotations on the methods that call it; those annotations are removed. The
  `UndefinedClass` handler for `Memcached` in `psalm.xml.dist` is only needed when the extension is
  missing, so `findUnusedIssueHandlerSuppression` is off instead of failing CI where the extension is
  present. No behaviour change.

## 2.1.4 (2026-11-12)

- **Psalm 7.3 passes.** CI installs the newest Psalm, whose purity and taint checks are stricter than the
  7.0 beta the repo was developed on, so the `Psalm` step had been failing since 2.1.1. No behaviour
  changed:
  - about 50 `@psalm-pure` / `@psalm-mutation-free` / `@psalm-external-mutation-free` annotations that
    were no longer true were removed (methods that read or write static properties such as `Config`,
    `Url`, `SchemaHelper`, `RateLimit\Storage`, or call `getenv()`, `file()` and friends; the removal
    cascades to their callers);
  - `Helpers/TracyFileSession` declares that the validated session id is safe as a file path, URL path
    and URL component (`@psalm-taint-escape`);
  - the remaining taint findings are suppressed per file in `psalm.xml.dist`, each with the reason:
    the response writer in `Lib/Kernel.php`, the `PDO::exec()` wrapper, `PdoRateLimitStore` (the table
    name is a developer-chosen constructor argument) and the `language_detector` class name.
  - `Controller::message()` checks `$this->view !== null` instead of `$this->view?->translator !== null`
    (the same condition, `translator` is never null).

## 2.1.3 (2026-11-12)

- **CI is green again.** The `PHPMD` and `Psalm` steps had been failing since 2.1.1; no behaviour changed.
  `Lib/Crawl/*` got the `@psalm-pure` / `@psalm-mutation-free` / `@psalm-immutable` annotations Psalm asked
  for, `Crawler` casts `getmypid()` to `int` and multiplies milliseconds by a float literal, and
  `tests/Crawl/CrawlTest.php` uses shorter test names, imports `ReflectionMethod` and no longer silences
  `rmdir()` with `@`.

## 2.1.2 (2026-11-12)

- **`latte-check` knows the Latte functions and filters an app registers.** It used to report
  `Unknown function order_cutoff_hour()` for a function that `App\Site` registers with
  `$this->view()->latte->addFunction(...)`, because the linter's own engine never ran the app's
  controllers. It now reads the source (nothing of the app is executed) in three places:
  1. `app/lib/Functions.php`, `Filters.php` and `Macros.php` (lower-case file names too): public static
     methods of `Functions.php` are functions, those of `Filters.php` are filters, `Macros.php` may list
     names in `getFunctions()` / `getFilters()`.
  2. Base controllers between a controller and `Noirapi\Lib\Controller` (usually `App\Site`): every
     `addFunction('name', ...)` / `addFilter('name', ...)` call with a literal name.
  3. The controller itself: the constructor and non-public helpers count for all its templates, a call
     inside a public method only for the templates that method renders with `display()`.
  Layouts and partials are rendered by many controllers, so they get everything found anywhere. A name
  that is not a string literal cannot be seen. Classes `Lib/LatteLint/RegistrationScanner` and
  `RegistrationAnalyzer`; `Checker` takes an optional `$libDir` (default: `lib` next to the controllers
  directory) and builds one engine per distinct set of known names; `EngineFactory::create()` takes
  `$extraFilters`. `App\Lib\Functions` is only read by the linter, nothing loads it at runtime.
## 2.1.1 (2026-10-26)

- **The dev server logs every request it serves** to `logs/dev-server.log`: status, method, full request
  URI (with the query string), wall-clock time, the request's CPU time (user + system) and PHP memory
  (current and peak), e.g. `[18:46:57] 200 GET /?a=1 55.7 ms cpu 53.2 ms mem 1.5 MB (peak 4.2 MB)`.
  Static files are served by PHP itself and are not timed.

## 2.1.0 (2026-10-26)

- **`noirapi latte-format [--check] [--indent=N|--tabs] [path...]`** tidies Latte templates: LF line
  endings, no trailing whitespace, at most one blank line in a row, a final newline, and every line
  indented by its HTML / Latte nesting (`{if}`/`{else}`/`{foreach}`..., multi-line tags). `<pre>`,
  `<textarea>`, `<script>`, `<style>` and comments are copied as written, and the output is compared
  with the input minus whitespace so only whitespace can change. Without paths it formats the views
  and layouts directories; `--check` writes nothing and exits 1 when a file would change (CI).
  Class `Noirapi\Lib\LatteLint\Formatter`.

## 2.0.1 (2026-10-26)

- **`noirapi crawl` no longer passes a failed login silently.** A server can accept the login POST and
  still redirect somewhere other than the login page, which looked like success. Now any page that
  ends on the login page after a successful-looking login is counted (`summary.login_redirects`),
  reported in `notes`, and the command exits 1; a login that fails outright sets
  `summary.login_failed` and also exits 1 (it used to exit 0 with zero pages crawled).
- **`NOIRAPI_ERROR_CAPTURE` accepts a relative directory.** Tracy refuses a relative log directory and
  exits with a 500 on every request; the path is now resolved against the working directory.

## 2.0.0 (2026-10-26)

- **`noirapi crawl <config.json>`** and **`NOIRAPI_ERROR_CAPTURE=<dir>`**, ported from 1.2.0: walk a
  site (optionally logged in) and attribute every Tracy log entry to the URL that caused it. The
  capture variable is only honoured for dev requests (`Config::isDev`). See `docs/crawl.md`.
- Allow nette/neon 4 and php-curl-class 12/13.
- **Trusted proxies.** `X-Forwarded-For/-Proto/-Host` and Cloudflare's `CF-Connecting-IP` are
  only believed from peers listed in the new `trusted_proxies` config (`cloudflare` expands to
  Cloudflare's ranges). **Breaking:** Cloudflare used to be trusted implicitly; apps behind it
  need `trusted_proxies: [cloudflare]` to keep getting the visitor's address.
- `Request::$clientIp`, and `Request::$https` / `$hostname` resolved through the trusted
  proxies. HTTPS detection fixes: `HTTPS=off` is no longer HTTPS, `SERVER_PORT` `'443'` (a
  string) is. Cookies get their `secure` flag from this, so it survives a TLS-terminating proxy.
- `Config::isDev(?string $clientIp)` is the only dev-mode check (`dev: true`, or the client in
  `dev_ips`, which now also takes CIDR ranges). **Fix:** `dev: false` used to switch dev mode on
  in controllers. `Utils::isDev()` / `Utils::getRealIp()` are deprecated.
- **Breaking:** `Request::$uri` is no longer URL-decoded. The path is decoded once, in `Route`,
  before dispatching (it used to be decoded twice, so `%2520` reached routes as a space).
- Request helpers: `input()`, `query()`, `has()`, typed `string()`, `int()`, `float()`,
  `bool()`, `enum()`, `array()`, `json()` / `body()`, `header()`, `isJson()`, `accepts()`,
  `wantsJson()`, `isMethod()`, `isSecure()`, `baseUrl()`. `CONTENT_TYPE` and `CONTENT_LENGTH`
  are now in `$request->headers`.
- `Request::fromSwoole()` works again (it read upper-case keys from Swoole's lower-case server
  array); `swoole.php` passes the raw body.
- **`FileUpload` checks the real content.** `allowedContentType()` and the image checks use the
  MIME type `finfo` detects, not the browser's `Content-Type` (which `getClientContentType()` still
  returns). `getContentType()` now returns the detected type. Wildcards such as `image/*` work,
  extensions compare case-insensitively, and a file `getimagesize()` can't read is rejected
  instead of raising a warning. Requires `ext-fileinfo`. **Breaking:** uploads whose content
  doesn't match the allowed types are now rejected.
- `Session::start()` hardens the session (strict mode, cookie-only IDs, `HttpOnly`, cookie name,
  lifetime, `SameSite` and `Secure` from `session.cookie`); `Session::regenerate()` for login and
  privilege changes (also drops the CSRF token), `Session::destroy()` for logout. The dev-mode
  session Tracy starts goes through it too.
- **`SudoMode` expires.** `grant()` stores an expiry (`auth.sudo_ttl`, default 900 s, or an
  explicit TTL); `isActive()` checks it and `remaining()` returns the seconds left. **Breaking:**
  elevations used to last the whole session; ones granted by the old version count as expired.
- **CSRF protection** (opt-in, `csrf: true`): `Noirapi\Lib\Security\Csrf`, the `{csrf}` and
  `{csrfToken}` Latte tags, the `X-CSRF-Token` header for AJAX, an Origin / Sec-Fetch-Site check,
  and `#[SkipCsrf]` for webhooks and token APIs. See `docs/security.md`.
- **Security headers** (opt-in, `security_headers:`): nosniff, frame options, Referrer-Policy,
  Permissions-Policy, COOP and HSTS (HTTPS only) on every response, each overridable, plus an
  optional Content-Security-Policy with a per-request nonce that views receive as `$nonce`.
- **Rate limiting** on `nikolaposa/rate-limit`: named limits from `rate_limits`, APCu /
  Memcached / PDO / memory storage (`rate_limiter`), an optional escalating block, the
  `#[RateLimited]` attribute, `TooManyRequestsException` answered with 429 + `Retry-After`, and
  a Tracy panel. Built-in defaults for `login`, `magic_link` and `totp`.
- Route maps controller exceptions in one place; an empty `NotFoundException` /
  `InternalServerError` message now falls back to the default text.
- **Magic links are complete**: `MagicLinkProvider::issue()` / `verify()` / `send()` with
  stateless tokens signed by `app_secret_key` and bound to a per-user fingerprint (e.g. the
  last-login time), so they expire (`auth.magic_link.ttl`) and work once without a token table.
  `send()` is rate-limited per email and IP. A default email template is bundled
  (`Templates/mail/magic-link.latte`; `Mail::setTemplate()` falls back to bundled templates).
- `Noirapi\Lib\Security\Signer`: purpose-bound HMAC-SHA256 signatures with `app_secret_key`.
- `PasswordProvider::verifyThrottled()` and `TotpProvider::verifyThrottled()` apply the `login`
  and `totp` rate limits. The OAuth `state` check uses `hash_equals()`.
- **Named routes and URL generation**: `Noirapi\Lib\Routing\Router` (a RouteCollector wrapper
  with names, groups with name prefixes, and an optional compiled-route cache in
  `temp/route-cache/`), `Url::to()` / `Url::absolute()` (pattern-checked, encoded, language
  prefix, extra parameters as the query string), the `{link}` Latte tag, the `url()` /
  `absoluteUrl()` Latte functions and `Controller::forwardTo()`. Opt-in: plain FastRoute
  `App\Route` classes keep working. See `docs/routing.md`.
- **CLI commands** through `vendor/bin/noirapi` (or `php noirapi/bin/console.php`):
  `cache:clear`, `config:check`, `routes:list`, `make:controller`, `make:model`, `key:generate`,
  `db:migrate`, plus app commands in `app/commands/` (`Noirapi\Lib\Console\Command`). See
  `docs/cli.md`.
- Fixes found by the new tests:
  - `Schema\Cidr` (single value) rejected valid CIDRs and accepted invalid ones; a CIDR without
    `/` raised a warning. Values are trimmed.
  - `Schema\Numeric` and `Schema\Port` accepted strings like `12abc` or `abc1` (the digit check
    wasn't anchored).
  - `Schema\Domain` ignored `required()` and failed on empty input.
  - `Schema\DateTime` / `Date` / `Time` accepted impossible dates (`2023-02-29` rolled over to
    March 1).
  - `Response::appendBody()` failed merging nested objects; `downloadFile()` / `inlineFile()`
    now send an RFC 6266 `Content-Disposition` (ASCII fallback plus `filename*`), so quotes and
    non-ASCII names no longer break the header.
  - **Breaking:** `{nonce}` prints `nonce="…"` (escaped) without a leading space, and is written
    `<script {nonce}>`; Latte 3 rejects `<script{nonce}>`.
- CI runs PHPStan (level 5) and Psalm 7 (level 4) with stubs for the optional `App\*` classes,
  and reports test coverage. Purity annotations were corrected where they were wrong (interfaces
  and abstract methods whose implementations do I/O) and added where Psalm 7 requires them.
- **Fix:** `Controller::restMessage()` always threw (it passed `ok:` to `RestMessage::new()`,
  whose parameter is `success`). OAuth results are immutable: tokens are set with
  `OAuthResult::withTokens()`.
- **Fix:** `Expect2::custom(SomeSchema::class)` always threw; it now returns the instance.
- Docs: configuration reference, validation, Swoole, routing, CLI, security and authentication
  guides; `UPGRADE.md` has a 2.0 checklist.
- Requires the stable `noirapi/database ^5.0` from Packagist: no `minimum-stability: beta` or
  VCS repository entry is needed any more.

## 1.1.1 (2026-09-28)

- Allow php-curl-class 12 and 13.

## 1.1.0 (2026-09-28)

- `Model` connects lazily: `$db` is a property hook, so the PDO opens on first use, not in the
  constructor. Constructing a model (directly, in a controller constructor or in an `#[AutoWire]`
  attribute) no longer touches the database. `connect()` and `getNewInstance()` still connect
  right away, and `getNewInstance()` no longer opens an unused pooled connection too.
  Connection errors now surface at the first query instead of at `new Model()`.
- The MySQL and SQLite session handlers open their PDO on first use, not at boot on every request.
- `Noirapi\Lib\AclCache::remember()` caches a built Laminas ACL in `temp/acl-cache/`,
  invalidated when the file that builds it changes.
- Quality gates: `composer phpmd` (PHPMD 3, `phpmd.xml`) and `composer phpcs` (PSR-12, phpcs 4)
  run in CI. `pdepend.yml.dist` switches pdepend to its memory cache (its file cache can report
  findings from a file's old content). The shared ruleset for apps is `noirapi/phpmd-ruleset`.
- Code cleanup for those gates, without changes to public method names: short variable and
  parameter names renamed, `@` operators replaced by checks, optional `App\` classes imported,
  `use` statements grouped per PSR-12.

## 1.0.1 (2026-09-28)

- Allow php-curl-class 10 and 11.

## 1.0.0 (2026-09-28)

First release as the Composer package `noirapi/framework` (github.com/noir-framework/framework).

- Composer layout: `Noirapi\Lib\Kernel::run($root)` / `Kernel::boot($root)` entry points,
  `vendor/bin/noirapi` for the dev server and Latte tools.
- Submodule layout keeps working: `kernel.php` and `include.php` are shims over the same kernel.
- Requires `noirapi/database ^5.0` instead of `opis/database`.
- `Config::setRoot()`, `Config::detectRoot()`, `Config::getFrameworkDir()`; bundled templates
  no longer assume the framework lives at `<root>/noirapi/`.
- Bin scripts honour `NOIRAPI_ROOT`.
- Rector sets for apps: `Rector/config/noirapi.php` (Opis\Database to Noirapi\Database, plus
  noirapi/database's set) and `Rector/config/composer-layout.php` (legacy entry points to the kernel).
- CI with automatic Packagist updates.

See [UPGRADE.md](UPGRADE.md).
