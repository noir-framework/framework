<?php

declare(strict_types=1);

namespace Noirapi\Lib\SignIn;

use Noirapi\Config;
use Noirapi\Exceptions\ConfigException;

/**
 * How a desktop app signs in to its hosted service: config `sign_in` (docs/sign-in.md).
 *
 *     sign_in:
 *         flow: browser                    # browser (default) or device
 *         client_id: myapp-desktop
 *         authorize_url: https://id.example.com/oauth/authorize
 *         token_url: https://id.example.com/oauth/token
 *         device_url: https://id.example.com/oauth/device   # the device flow only
 *         scope: 'openid offline_access'
 *         resource: https://api.example.com                 # optional (RFC 8707)
 *         return_path: /sign-in/done                        # the browser flow's way back into the app
 *
 * @psalm-api
 */
final readonly class SignInConfig
{
    public const string BROWSER = 'browser';
    public const string DEVICE = 'device';

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public string $flow,
        public string $clientId,
        public string $tokenUrl,
        public string $authorizeUrl = '',
        public string $deviceUrl = '',
        public string $scope = '',
        public string $resource = '',
        public string $returnPath = '/sign-in/done',
    ) {
    }

    /**
     * @param array<array-key, mixed> $config
     * @throws ConfigException when a setting the flow needs is missing or not https
     *
     * @psalm-pure
     */
    public static function fromArray(array $config): self
    {
        $text = static fn (string $key, string $default = ''): string
            => is_string($config[$key] ?? null) ? (string) $config[$key] : $default;
        $self = new self(
            $text('flow', self::BROWSER),
            $text('client_id'),
            $text('token_url'),
            $text('authorize_url'),
            $text('device_url'),
            $text('scope'),
            $text('resource'),
            $text('return_path', '/sign-in/done'),
        );
        if (! in_array($self->flow, [self::BROWSER, self::DEVICE], true)) {
            throw new ConfigException('sign_in.flow must be browser or device');
        }
        if ($self->clientId === '') {
            throw new ConfigException('sign_in.client_id is required');
        }
        $urls = ['token_url' => $self->tokenUrl];
        $urls += $self->flow === self::BROWSER ? ['authorize_url' => $self->authorizeUrl] : ['device_url' => $self->deviceUrl];
        foreach ($urls as $key => $url) {
            if (! str_starts_with($url, 'https://')) {
                throw new ConfigException("sign_in.$key must be an https URL");
            }
        }
        if (! str_starts_with($self->returnPath, '/') || str_starts_with($self->returnPath, '//')) {
            throw new ConfigException('sign_in.return_path must be a path of the app, e.g. /sign-in/done');
        }

        return $self;
    }

    /**
     * @throws ConfigException
     *
     * @psalm-impure
     */
    public static function fromConfig(): self
    {
        $config = Config::get('sign_in');
        if (! is_array($config)) {
            throw new ConfigException('sign_in is not configured');
        }

        return self::fromArray($config);
    }
}
