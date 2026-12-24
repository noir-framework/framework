<?php

declare(strict_types=1);

namespace Noirapi\Auth\Providers;

use Noirapi\Auth\Contracts\AuthProviderInterface;
use Noirapi\Exceptions\ConfigException;
use Noirapi\Exceptions\TooManyRequestsException;
use Noirapi\Lib\RateLimit\RateLimit;
use Override;
use RobThree\Auth\Providers\Qr\BaconQrCodeProvider;
use RobThree\Auth\TwoFactorAuth;
use RobThree\Auth\TwoFactorAuthException;
use SensitiveParameter;

/**
 * TOTP (Time-based One-Time Password) provider wrapping RobThree\Auth (robthree/twofactorauth ^3,
 * with bacon/bacon-qr-code for QR codes).
 *
 * Usage:
 *   $totp = $authManager->getTotpProvider();
 *
 *   // During setup — show QR code
 *   $secret = $totp->createSecret();
 *   $qrUri  = $totp->getQRCodeUri($user->email, $secret);
 *
 *   // Verify a submitted code, once (null: wrong or used); store the answer with the user
 *   $step = $totp->verifyOnce($storedSecret, $submittedCode, 'user:' . $user->id, $user->totp_step);
 *
 * Window guidelines (each unit = 30 s):
 *   Login verification  → window = 2  (±1 min, tight)
 *   Setup confirmation  → window = 20 (±10 min, allows slow setup)
 *   Disable / sudo      → window = 2: a wider one accepts more codes at once, so guessing is easier
 *
 * @psalm-api
 */
class TotpProvider implements AuthProviderInterface
{
    private TwoFactorAuth $tfa;

    /**
     * QR codes are rendered locally as SVG (bacon). Never use an HTTP QR provider: it would send
     * the TOTP secret to a third-party service.
     *
     * @param string $issuer
     * @throws TwoFactorAuthException
     */
    public function __construct(string $issuer)
    {
        $this->tfa = new TwoFactorAuth(new BaconQrCodeProvider(format: 'svg'), $issuer);
    }

    /* ── AuthProviderInterface ───────────────────────────────── */

    /**
     * @psalm-pure
     */
    #[Override]
    public function getName(): string
    {
        return 'totp';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getLabel(): string
    {
        return 'Authenticator App';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getIcon(): string
    {
        return 'bi-shield-lock';
    }

    /* ── TOTP operations ─────────────────────────────────────── */

    /**
     * Generate a new TOTP secret key (Base32-encoded, 160-bit).
     *
     * @throws TwoFactorAuthException
     * @noinspection PhpUnused
     */
    public function createSecret(): string
    {
        return $this->tfa->createSecret();
    }

    /**
     * Build a QR code data URI (SVG, rendered locally) for display in a browser <img> tag.
     *
     * @param string $accountName  Typically the user's email address.
     * @param string $secret       The secret returned by createSecret().
     * @throws TwoFactorAuthException
     * @noinspection PhpUnused
     */
    public function getQRCodeUri(string $accountName, #[SensitiveParameter] string $secret): string
    {
        return $this->tfa->getQRCodeImageAsDataUri($accountName, $secret);
    }

    /**
     * Verify a 6-digit TOTP code against the stored secret.
     *
     * @param string $storedSecret Value from users.tfa column.
     * @param string $code User-submitted 6-digit code.
     * @param int $window Clock-drift tolerance in 30-second steps.
     * @return bool
     */
    public function verify(
        #[SensitiveParameter]
        string $storedSecret,
        #[SensitiveParameter]
        string $code,
        int $window = 2,
    ): bool {
        // the codes of an empty secret are the same for everyone
        return $storedSecret !== '' && $this->tfa->verifyCode($storedSecret, $code, $window);
    }

    /**
     * verify(), counting the attempt against the `totp` rate limit for $key (e.g. the user id):
     * by default 5 in 15 minutes.
     *
     * @throws TooManyRequestsException
     * @throws ConfigException
     */
    public function verifyThrottled(
        #[SensitiveParameter]
        string $storedSecret,
        #[SensitiveParameter]
        string $code,
        string $key,
        int $window = 2,
    ): bool {
        RateLimit::for('totp')->check($key);

        return $this->verify($storedSecret, $code, $window);
    }

    /**
     * verifyThrottled(), accepting each code once. A code stays valid for the whole window (some minutes), so someone
     * who saw it typed could use it too. The provider keeps nothing: store the time step it answers with the account
     * and pass it as $lastStep the next time. A code of that step or an older one is refused.
     *
     * @param ?int $lastStep the step of the account's last accepted code, null when there is none
     * @return ?int the code's time step, or null when the code is wrong or was used
     * @throws TooManyRequestsException
     * @throws ConfigException
     */
    public function verifyOnce(
        #[SensitiveParameter]
        string $storedSecret,
        #[SensitiveParameter]
        string $code,
        string $key,
        ?int $lastStep,
        int $window = 2,
    ): ?int {
        RateLimit::for('totp')->check($key);

        $step = 0;
        $matches = $storedSecret !== '' && $this->tfa->verifyCode($storedSecret, $code, $window, null, $step);

        return $matches && $step > ($lastStep ?? 0) ? $step : null;
    }
}
