### Starting the session

Start the session with `Session::start()` (usually in the app's base controller, where
`session_start()` used to be). It turns on `session.use_strict_mode` (unknown or expired IDs
are replaced, not adopted), cookie-only session IDs, an `HttpOnly` cookie, and the cookie
settings below:

```neon
session:
    cookie:
        name: app_session   # default: PHP's session.name
        lifetime: 0         # seconds; 0 = until the browser closes
        samesite: Lax       # Lax | Strict | None (None forces Secure)
        secure: auto        # auto = when the request is HTTPS (see trusted_proxies); or true / false
        domain: ''          # default: the cookie_domain setting, else the current host
    max_age: 2592000        # seconds; see below. 0 or unset = no limit
```

`max_age` is an absolute limit on a session's life, counted from its last `Session::regenerate()`
(the sign-in). `session.gc_maxlifetime` counts from the last request instead, so a session that
keeps being used, by its owner or by someone who copied its ID, would otherwise never end. When
`Session::start()` finds a session older than `max_age`, it starts over empty under a new ID, and
the user signs in again. The time is kept in the session under `SessionAge::KEY`.

```php
use Noirapi\Lib\Session;

Session::start();

// after a successful login, logout, or any change of privileges:
Session::regenerate();   // new session ID, same data; the CSRF token is re-created

// on logout:
Session::destroy();      // clears the data, expires the cookie, deletes the stored session
```

### Locking after a restart (desktop apps)

The noirapi desktop shell gives every start of the app a random id (`getenv('NOIRAPI_LAUNCH_ID')`).
`Noirapi\Lib\Session\LaunchLock` keeps the last one a session saw, so a desktop app that stays signed in across
restarts can still ask for the password after one, when its user wants that:

```php
use Noirapi\Lib\Session\LaunchLock;

if (LaunchLock::observe() && $user->lockOnStart) {   // the first request since the app was started again
    LaunchLock::lock();
}
if (LaunchLock::isLocked()) {
    // every page but the unlock page and sign-out leads to the unlock page, which asks for the password
}
LaunchLock::unlock();   // the password was right
```

The sign-in stays while the session is locked. Without a launch id (a hosted app, `php -S`) `observe()` never reports
a new launch, so nothing locks. For a desktop app to stay signed in at all, give its session cookie a `lifetime`:
WebView2 forgets session-only cookies when the app closes.

### Sudo mode

`Noirapi\Auth\SudoMode` marks the session as re-authenticated for a limited time:

```php
SudoMode::grant();          // after the user re-enters a TOTP code or password
SudoMode::isActive();       // true for auth.sudo_ttl seconds (default 900)
SudoMode::remaining();      // seconds left
SudoMode::revoke();         // e.g. on logout
```

It also ends with `Session::regenerate()`, so whoever signs in next on the session confirms again. A `grant()` in the same
request as the `regenerate()` stays, in either order.

```neon
auth:
    sudo_ttl: 900
```

### Session handlers

The session driver is configured in `app/config/*.neon` under the `session:` key.
`session.gc_maxlifetime` from `php.ini` is used as the lifetime for all drivers — no
separate config key is needed.

---

#### MySQL

Stores sessions in a `sessions` table.

```neon
session: [
    driver: 'mysql'
    dsn:    'host=localhost;dbname=db_name'
    user:   'db_user'
    pass:   'db_pass'
]
```

Create the table once:

```sql
CREATE TABLE `sessions` (
    `id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `data` mediumblob NOT NULL,
    `last_activity` int UNSIGNED NOT NULL,
    PRIMARY KEY (`id`),
    KEY `last_activity` (`last_activity`)
);
```

---

#### SQLite

Stores sessions in a single `.db` file. The table is created automatically on first use.

```neon
session: [
    driver: 'sqlite'
    dsn:    'sessions.db'
]
```

`dsn` is relative to the project `data/` directory unless it starts with `/` or is `:memory:`:

```neon
# absolute path
session: [
    driver: 'sqlite'
    dsn:    '/var/lib/myapp/sessions.db'
]

# in-memory (testing only — data lost on process exit)
session: [
    driver: 'sqlite'
    dsn:    ':memory:'
]
```

---

#### Memcached

Stores sessions in Memcached. Expiry is enforced natively by the Memcached TTL, so
no GC table is required. The `ext-memcached` PHP extension must be installed.

```neon
session: [
    driver: 'memcached'
    dsn:    'localhost:11211'
    prefix: 'sess_'
]
```

`prefix` is optional (default `sess_`). Useful when multiple apps share one Memcached
instance.

Multiple servers are not supported via the config — if you need a pool, extend
`MemcachedSessionHandler` and override the constructor.

---

#### Stale-session protection

All drivers guard against stolen session cookies that arrive after the session has
expired but before GC has deleted the row:

- **MySQL / SQLite** — `doRead()` checks `last_activity` against
  `session.gc_maxlifetime` on every read. An expired row is deleted immediately and
  the session is treated as missing.
- **Memcached** — the TTL set on `mc->set()` matches `session.gc_maxlifetime`, so
  expired keys are never returned.

With `Session::start()`, `session.use_strict_mode` makes PHP issue a fresh session ID
whenever the cookie names a session that doesn't exist (any more), so a stale or stolen
cookie is never adopted.

---

#### Omitting the session block

If no `session:` block is present in the NEON config, PHP's default file-based session
handler is used unchanged.
