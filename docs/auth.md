# Authentication

`Noirapi\Auth` provides the building blocks. The app owns the users table, the routes and
what "signed in" means (usually a user object in the session).

| Piece | Class |
|---|---|
| Registry built from config | `AuthManager` |
| Email + password | `Providers\PasswordProvider` |
| Passwordless email links | `Providers\MagicLinkProvider` |
| Two-factor codes (TOTP) | `Providers\TotpProvider` |
| GitHub / Google sign-in | `Providers\GitHubProvider`, `Providers\GoogleProvider` (OAuth 2.0) |
| Re-authentication for sensitive actions | `SudoMode` |

## Configuration

```neon
app_secret_key: 'base64 of 32+ random bytes'   # php -r 'echo base64_encode(random_bytes(32));'

mail:
    dsn: 'smtp://user:pass@smtp.example.com:587?require_tls=true'
    from: 'no-reply@example.com'

auth:
    sudo_ttl: 900
    totp:
        issuer: 'My App'           # shown in authenticator apps
    magic_link:
        enabled: true              # needs mail.dsn and app_secret_key
        ttl: 900                   # seconds
        path: '/auth/magic-link'   # links are <appUrl><path>/<token>
    google:
        client_id: '...'
        client_secret: '...'
        redirect_uri: 'https://app.example.com/auth/oauth/google/callback'
    github:
        client_id: '...'
        client_secret: '...'
        redirect_uri: 'https://app.example.com/auth/oauth/github/callback'

rate_limits:               # optional: these are the built-in defaults
    login:      {limit: 5, per: 60, block_after: 5, block_for: 900}   # per IP, and per e-mail from one IP
    login_email: {limit: 20, per: 900}                                # per e-mail from every IP together
    magic_link: {limit: 3, per: 900}
    totp:       {limit: 5, per: 900}
```

```php
$auth = AuthManager::fromConfig(Config::get('auth') ?? [], Config::get('mail') ?? [], $request->publicUrl());
```

The last argument goes into the emailed links, so set `public_url: 'https://app.example.com'` in the config.
`publicUrl()` answers it. Without it, the address comes from the request's `Host` header, which the client chooses: anyone
could have your site mail a user a working sign-in link that leads to their host. If the site has several addresses,
leave `public_url` out and list them in [`trusted_hosts`](security.md#trusted-hosts).

Whatever the method, after a successful sign-in call `Session::regenerate()` (new session ID,
new CSRF token) before storing the user in the session.

## Passwords

`PasswordProvider` gets a lookup closure, so it knows nothing about your database. Unknown
emails still cost a bcrypt check, so response times don't reveal which accounts exist.

```php
$passwords = new PasswordProvider(fn (string $email): ?array => $users->credentials($email));
// the closure returns ['password' => <password_hash()>, 'name' => ?string, 'avatar_url' => ?string] or null

$device = $request->cookies[KnownDevices::COOKIE] ?? null;
$result = $passwords->verifyThrottled($email, $password, $request->clientIp, is_string($device) ? $device : null);
if ($result === null) { /* wrong email or password */ }

// after the sign-in has succeeded (and after the TOTP step, if there is one):
KnownDevices::remember($this->response, is_string($device) ? $device : null, $email);
```

To move old password hashes to today's algorithm and cost, give a third argument that stores the new hash. It is called
after a correct password whose hash is out of date (an app with its own algorithm or cost adds `algorithm:` and
`options:`, as for `password_hash()`):

```php
$passwords = new PasswordProvider(
    fn (string $email): ?array => $users->credentials($email),
    rehash: fn (string $email, string $hash) => $users->storePasswordHash($email, $hash),
);
```

`verifyThrottled()` counts the attempt against the rate limits and throws `TooManyRequestsException`
(a 429 page, see [security](security.md#rate-limiting)) when one is used up:

- `login`, strict, per client IP and per e-mail from that IP: one address cannot guess;
- `login_email`, looser and without a block, per e-mail from every address together: guessing
  spread over many addresses is slowed down too.

A limit per e-mail alone lets anyone who knows the e-mail lock its owner out by failing on purpose.
So a browser that has signed in as that e-mail before skips `login_email`: `KnownDevices` keeps a
`noir_device` cookie with a token per e-mail (the expiry and an HMAC with `app_secret_key`; no
account name in it, the last 5 e-mails per browser, a year each). The per-IP limits still apply
to it, and the password is still checked. Without `app_secret_key` no browser is known.
`verify()` is the same check without throttling. The limit keys hold hashes, not e-mail addresses.

Unknown emails cost as much time as a hash with today's default cost. If the stored hashes have another one, the time tells
them apart: pass `rehash:` so that they catch up.

## Magic links

Tokens are stateless and signed with `app_secret_key`. The signature also covers a
**fingerprint** you choose per user: any value that changes when the user signs in, such as the
last-login timestamp. Signing in therefore invalidates every link sent before, so each link
works once, and no token table is needed. Links also expire after `ttl` seconds.

```php
$magic = $auth->getMagicLinkProvider();

// POST /auth/magic-link: "email me a sign-in link"
$magic->throttle($email, $request->clientIp);    // `magic_link`, per IP and per email (TooManyRequestsException)
$user = $users->byEmail($email);
if ($user !== null) {
    // Throws a RuntimeException when the mail server did not take the mail.
    $magic->sendEmail($user->email, $user->name, $magic->issue($user->email, (string) $user->last_login_at));
}
// Answer the same either way, so the form doesn't reveal which emails have accounts.

// GET /auth/magic-link/{token}
$email = $magic->verify($token, fn (string $email): ?string => $users->lastLoginAt($email));
if ($email === null) { /* invalid, expired or already used */ }
if (! $users->useLogin($email, $seen)) { /* used a moment ago */ }   // invalidates this and every older link
Session::regenerate();
```

- **Count before the lookup**, as above. `send()` does both in one call, but then only known emails are counted, and after
  three tries the answers differ between emails with and without an account.
- **Queue the mail** where you can: sending it takes a second that an unknown email does not.
- **Once means once** only with a conditional update: remember the last login that `verify()`'s closure read (`$seen`),
  and let `useLogin()` run `UPDATE users SET last_login_at = :now WHERE email = :email AND last_login_at <=> :seen` and
  answer whether it changed a row. Use a column with microseconds, or two sign-ins in one second leave a link alive.
- **The second factor still counts.** A user with TOTP enters the code after a link too, and after GitHub or Google.

The email is rendered from `app/templates/magic-link.latte` when the app has one, else from the
framework's `Templates/mail/magic-link.latte`. Both get `$name`, `$magicUrl` and `$ttlMinutes`.
`issue()` and `url()` are there if you send the email yourself.

The link contains the email address (base64-encoded, not encrypted), so it shows in the
recipient's browser history.

## TOTP (two-factor codes)

```php
$totp = $auth->getTotpProvider();

$secret = $totp->createSecret();                               // store in the users table
$qr     = $totp->getQRCodeUri($user->email, $secret);          // <img src="{$qr}">

$step = $totp->verifyOnce($user->totp_secret, $code, 'user:' . $user->id, $user->totp_step);
if ($step === null || ! $users->useTotpStep($user->id, $step)) { /* wrong or already used */ }
```

A code stays valid for some minutes (`$window`), so someone who saw it typed could sign in with it too. `verifyOnce()`
answers the time step of the code; store it with the user (`totp_step INT UNSIGNED NULL`), and that code and older ones
are refused. Store it with a condition, so of two requests with one code only one gets in: `useTotpStep()` runs
`UPDATE users SET totp_step = :step WHERE id = :id AND (totp_step IS NULL OR totp_step < :step)` and answers whether it
changed a row. Clear the column when the user sets up a new secret.

`verifyThrottled()` is the same without the once: it answers true or false. Both apply the `totp` limit per key;
brute-forcing a 6-digit code is otherwise feasible. QR codes are rendered locally (bacon/bacon-qr-code), so the secret never
leaves the server.

## OAuth (GitHub, Google)

```php
// GET /auth/oauth/{provider}
return $this->forward($auth->get('github')->getRedirectUrl());

// GET /auth/oauth/{provider}/callback
['result' => $result, 'action' => $action] = $auth->get('github')->handleCallback($this->request->get);
// $result: OAuthResult with provider, providerUserId, email, emailVerified, name, avatarUrl, accessToken, refreshToken,
//          tokenExpiresAt
```

`emailVerified` is true only when the provider says it has verified the address: Google's `verified_email` or
`email_verified`, GitHub's verified primary address (when the profile hides the email and it is read from the
account's addresses). Before treating the address as proof that the user owns it (linking to an existing account
with that email, skipping your own confirmation mail), check `emailVerified`. Check too that the local account's email
was confirmed: otherwise someone registers with a stranger's email and a password of their own, waits for the owner to
sign in with Google, and shares the account with them from then on. An account whose email was never confirmed should lose
its password when it is linked. Afterwards find the account by provider and `providerUserId`, not by email.

The `state` parameter is generated per redirect, kept in the session and checked on the callback. So is a PKCE verifier
(S256): the provider gives tokens for the code only to whoever started the sign-in.
`$action` is what you passed to `getRedirectUrl()` (`login`, or e.g. `connect` to link an
account). Other providers extend `OAuthProvider`; one whose service supports PKCE should
override `usesPkce()` to return true.

## Sudo mode

Ask for the password or a TOTP code again before sensitive actions (changing the email,
disabling 2FA, deleting the account):

```php
if (! SudoMode::isActive()) {
    Session::set('return', null, $this->request->uri);
    return $this->forward('/auth/confirm');
}

// after the user re-confirmed:
SudoMode::grant();          // for auth.sudo_ttl seconds (default 900)
SudoMode::remaining();      // seconds left
SudoMode::revoke();         // on logout
```
