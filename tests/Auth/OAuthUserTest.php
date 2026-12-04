<?php

declare(strict_types=1);

namespace Noirapi\Tests\Auth;

use Noirapi\Auth\OAuthResult;
use Noirapi\Auth\Providers\GitHubProvider;
use Noirapi\Auth\Providers\GoogleProvider;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the providers make of the profile the provider's API answers with (no network: bearerGet is replaced).
 */
final class OAuthUserTest extends TestCase
{
    /**
     * @param array<string, array<mixed>> $answers by URL
     */
    private static function google(array $answers): GoogleProvider
    {
        return new class ($answers) extends GoogleProvider {
            /** @param array<string, array<mixed>> $answers */
            public function __construct(private readonly array $answers)
            {
                parent::__construct('id', 'secret', 'https://app.test/callback');
            }

            #[Override]
            protected function bearerGet(string $url, string $accessToken, array $extraHeaders = []): array
            {
                return $this->answers[$url] ?? [];
            }
        };
    }

    /**
     * @param array<string, array<mixed>> $answers by URL
     */
    private static function github(array $answers): GitHubProvider
    {
        return new class ($answers) extends GitHubProvider {
            /** @param array<string, array<mixed>> $answers */
            public function __construct(private readonly array $answers)
            {
                parent::__construct('id', 'secret', 'https://app.test/callback');
            }

            #[Override]
            protected function bearerGet(string $url, string $accessToken, array $extraHeaders = []): array
            {
                return $this->answers[$url] ?? [];
            }
        };
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function googleVerification(): iterable
    {
        yield 'userinfo v2, verified' => [['verified_email' => true], true];
        yield 'userinfo v2, not verified' => [['verified_email' => false], false];
        yield 'OpenID Connect, verified' => [['email_verified' => true], true];
        yield 'OpenID Connect, not verified' => [['email_verified' => false], false];
        yield 'older ID token string' => [['email_verified' => 'true'], true];
        yield 'string false' => [['email_verified' => 'false'], false];
        yield 'truthy but not true' => [['verified_email' => 1], false];
        yield 'absent' => [[], false];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('googleVerification')]
    public function testGoogleEmailVerified(array $fields, bool $expected): void
    {
        $profile = ['id' => '42', 'email' => ' Ann@Example.COM ', 'name' => 'Ann'] + $fields;
        $result = self::google(['https://www.googleapis.com/oauth2/v2/userinfo' => $profile])->fetchUser('token');

        self::assertSame('ann@example.com', $result->email);
        self::assertSame($expected, $result->emailVerified);
    }

    public function testGitHubVerifiedFromItsAddressList(): void
    {
        $hidden = self::github([
            'https://api.github.com/user' => ['id' => 7, 'login' => 'ann'],
            'https://api.github.com/user/emails' => [
                ['email' => 'old@example.com', 'primary' => false, 'verified' => true],
                ['email' => 'Ann@Example.com', 'primary' => true, 'verified' => true],
            ],
        ])->fetchUser('token');
        self::assertSame('ann@example.com', $hidden->email);
        self::assertTrue($hidden->emailVerified);

        $public = self::github(['https://api.github.com/user' => ['id' => 7, 'email' => 'ann@example.com']])
            ->fetchUser('token');
        self::assertFalse($public->emailVerified, 'the profile email carries no verification flag');
    }

    public function testTokensKeepTheVerification(): void
    {
        $result = new OAuthResult(provider: 'google', providerUserId: '42', email: 'ann@example.com', emailVerified: true);

        self::assertTrue($result->withTokens('access', 'refresh', 123)->emailVerified);
        self::assertFalse(new OAuthResult('google', '42')->withTokens('access', null, null)->emailVerified);
    }
}
