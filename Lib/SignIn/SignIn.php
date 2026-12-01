<?php

declare(strict_types=1);

namespace Noirapi\Lib\SignIn;

use Noirapi\Exceptions\ConfigException;

/**
 * The app's sign-in, the way its config `sign_in.flow` chooses: in the browser (BrowserSignIn) or with a code
 * (DeviceSignIn). docs/sign-in.md.
 *
 * @psalm-api
 */
final class SignIn
{
    /**
     * @throws ConfigException
     *
     * @psalm-impure
     */
    public static function fromConfig(?Transport $transport = null): BrowserSignIn|DeviceSignIn
    {
        $config = SignInConfig::fromConfig();
        $transport ??= new CurlTransport();

        return $config->flow === SignInConfig::DEVICE
            ? new DeviceSignIn($config, $transport)
            : new BrowserSignIn($config, $transport);
    }
}
