<?php

declare(strict_types=1);

namespace Noirapi\Tests\Auth;

use Noirapi\Auth\OAuthResult;
use Noirapi\Auth\Providers\GitHubProvider;
use Noirapi\Auth\Providers\GoogleProvider;
use Noirapi\Auth\Providers\OAuthProvider;
use Override;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The PKCE challenge of a sign-in at another provider and its verifier (no network: exchangeCode is replaced).
 */
final class OAuthPkceTest extends TestCase
{
    #[Before]
    #[After]
    public function reset(): void
    {
        $_SESSION = [];
    }

    public function testTheVerifierMatchesTheChallenge(): void
    {
        $provider = self::provider(true);
        parse_str((string) parse_url($provider->getRedirectUrl('connect'), PHP_URL_QUERY), $sent);
        $answer = $provider->handleCallback(['state' => $sent['state'], 'code' => 'c1']);

        $verifier = (string) $provider->fields['code_verifier'];
        self::assertMatchesRegularExpression('/^[A-Za-z0-9._~-]{43,128}$/', $verifier);
        self::assertSame('S256', $sent['code_challenge_method']);
        self::assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            $sent['code_challenge'],
        );
        self::assertSame('connect', $answer['action']);
        self::assertSame([], $_SESSION, 'used once');
    }

    public function testWithoutPkce(): void
    {
        $provider = self::provider(false);
        parse_str((string) parse_url($provider->getRedirectUrl(), PHP_URL_QUERY), $sent);
        $provider->handleCallback(['state' => $sent['state'], 'code' => 'c1']);

        self::assertArrayNotHasKey('code_challenge', $sent);
        self::assertSame([], $provider->fields);
    }

    public function testGitHubAndGoogleSendAChallenge(): void
    {
        foreach ([GitHubProvider::class, GoogleProvider::class] as $class) {
            $url = new $class('id', 'secret', 'https://app.test/callback')->getRedirectUrl();
            self::assertStringContainsString('&code_challenge_method=S256', $url, $class);
        }
    }

    public function testAListInsteadOfACodeIsRefused(): void
    {
        $provider = self::provider(true);
        parse_str((string) parse_url($provider->getRedirectUrl(), PHP_URL_QUERY), $sent);

        $this->expectException(RuntimeException::class);
        $provider->handleCallback(['state' => $sent['state'], 'code' => ['c1']]);
    }

    private static function provider(bool $pkce): OAuthProvider
    {
        return new class ($pkce) extends OAuthProvider {
            /** @var array<string, string> what the token request would add */
            public array $fields = [];

            public function __construct(private readonly bool $pkce)
            {
                parent::__construct('id', 'secret', 'https://app.test/callback');
            }

            #[Override]
            public function getName(): string
            {
                return 'test';
            }

            #[Override]
            public function getLabel(): string
            {
                return 'Test';
            }

            #[Override]
            public function getIcon(): string
            {
                return '';
            }

            #[Override]
            public function fetchUser(string $accessToken): OAuthResult
            {
                return new OAuthResult('test', '1');
            }

            #[Override]
            protected function getAuthorizationUrl(): string
            {
                return 'https://provider.test/authorize';
            }

            #[Override]
            protected function getTokenUrl(): string
            {
                return 'https://provider.test/token';
            }

            #[Override]
            protected function getScopes(): array
            {
                return ['email'];
            }

            #[Override]
            protected function usesPkce(): bool
            {
                return $this->pkce;
            }

            #[Override]
            protected function exchangeCode(string $code): array
            {
                $this->fields = $this->pkceFields();

                return ['access_token' => 'token for ' . $code];
            }
        };
    }
}
