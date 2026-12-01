# Signing a desktop app in to its hosted service

A desktop app on the noirapi desktop shell signs in to its hosted service in the **system browser**, never in its own
window (RFC 8252: there the app could read the password, and the user cannot see whose page it is). It does so one of
two ways, and the app's config chooses:

| `sign_in.flow` | How | The user |
| --- | --- | --- |
| `browser` (default) | OAuth 2.1 authorization code + PKCE; the shell catches the redirect on `127.0.0.1` (RFC 8252 §7.3) | approves in the browser that opens; the app carries on by itself |
| `device` | Device Authorization Grant (RFC 8628) | opens the link the app shows and types its code |

Use `browser` unless the PC's browser cannot reach `127.0.0.1` or the user signs in from another device: a device code
can be phished (the attacker sends the victim a code of their own), so a server offers it only where it is needed.
The shell's side is in the desktop repository's `docs/desktop-sign-in.md`.

## Config

```neon
sign_in:
    flow: browser
    client_id: myapp-desktop                              # a first-party public client of the server
    authorize_url: https://id.example.com/oauth/authorize # browser
    device_url: https://id.example.com/oauth/device       # device
    token_url: https://id.example.com/oauth/token
    scope: 'openid offline_access'
    resource: https://api.example.com                     # optional (RFC 8707)
    return_path: /sign-in/done                            # browser: where the shell sends the window back
```

Every URL must be https. On a noirapi server, register the app as a first-party client (`OAuthConfig::$clients`,
`FirstPartyClient`) with a loopback redirect such as `http://127.0.0.1/cb`: the server accepts it on any port.

## In the browser

```php
use Noirapi\Lib\SignIn\SignIn;
use Noirapi\Lib\SignIn\SignInError;
use Noirapi\Lib\SignIn\TokenStore;

// the "Sign in" button: the action's own page ("Continue in your browser") is shown meanwhile
public function signIn(): Response
{
    return SignIn::fromConfig()->start($this->response);
}

// return_path: the shell sends the window here with code, state and redirect_uri (or error)
public function done(): Response
{
    try {
        TokenStore::forApp()->save(SignIn::fromConfig()->finish($_GET));
    } catch (SignInError $e) {
        // $e->error: access_denied, timeout (10 minutes), cancelled (a newer sign-in), invalid_grant, …
        return $this->message($e->getMessage())->forward('/');
    }

    return $this->forward('/');
}
```

`start()` keeps the `state` and the PKCE verifier in the session; `finish()` checks `state` (an answer for another
sign-in never reaches the server), exchanges the code with the verifier and the shell's `redirect_uri`, and forgets the
sign-in, so a second `finish()` fails.

## With a code

```php
$signIn = SignIn::fromConfig();           // a DeviceSignIn when sign_in.flow is device
$shown = $signIn->start();                // user_code, verification_uri, verification_uri_complete, expires_in
// the page shows $shown['user_code'] and a link to $shown['verification_uri'] (the shell opens it in the browser),
// then asks the app every few seconds:
$result = $signIn->poll();                // Tokens, or the seconds to wait before asking again
```

`poll()` never asks the server sooner than its interval (a poll in between only says how long to wait) and adds 5 s
when the server says `slow_down`. `access_denied` and `expired_token` end it with a `SignInError`. The device code stays
in the session, never in the page.

## The tokens

`TokenStore::forApp()` keeps them in the app's data folder (`data/sign-in.tokens`), sealed with sodium's secretbox
under a key derived from `app_secret_key` (on the desktop shell, the per-install `data\secret.key`, under DPAPI on
Windows). A file another key cannot open, or changed bytes, reads as signed out. `clear()` signs out.

`TokenRefresh::refresh($tokens)` gets new ones from the refresh token (`Tokens::expired()` says when, 30 s early);
save what comes back, since a rotating server sends a new refresh token each time. `invalid_grant` means: sign in
again.
