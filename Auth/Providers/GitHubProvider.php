<?php

declare(strict_types=1);

namespace Noirapi\Auth\Providers;

use Noirapi\Auth\OAuthResult;
use Override;
use RuntimeException;
use SensitiveParameter;

/**
 * GitHub OAuth 2.0 provider.
 *
 * Required NEON config:
 *   auth:
 *     gitHub:
 *       client_id: '…'
 *       client_secret: '…'
 *       redirect_uri: 'https://yourdomain.com/auth/oauth/github/callback'
 *
 * GitHub: Settings → Developer settings → OAuth Apps → New OAuth App
 * Scopes needed: read:user, user:email
 *
 * @psalm-api
 */
class GitHubProvider extends OAuthProvider
{
    private const string USER_AGENT = 'noirapi-oauth/1.0';

    /**
     * @psalm-pure
     */
    #[Override]
    public function getName(): string
    {
        return 'github';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getLabel(): string
    {
        return 'GitHub';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getIcon(): string
    {
        return 'bi-github';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getAuthorizationUrl(): string
    {
        return 'https://github.com/login/oauth/authorize';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getTokenUrl(): string
    {
        return 'https://github.com/login/oauth/access_token';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function usesPkce(): bool
    {
        return true;
    }

    /**
     * @return string[]
     *
     * @psalm-pure
     */
    #[Override]
    protected function getScopes(): array
    {
        return ['read:user', 'user:email'];
    }

    /**
     * @throws RuntimeException
     */
    #[Override]
    public function fetchUser(#[SensitiveParameter] string $accessToken): OAuthResult
    {
        $headers = ['User-Agent' => self::USER_AGENT];

        $data = $this->bearerGet('https://api.github.com/user', $accessToken, $headers);

        if (empty($data['id'])) {
            throw new RuntimeException('GitHub did not return a user ID.');
        }

        /* GitHub allows users to keep their primary email private.
           If not returned in the user object, fetch the verified primary one. */
        $email = null;
        $verified = false;

        if (! empty($data['email'])) {
            $email = strtolower(trim($data['email']));
        } else {
            $emails = $this->bearerGet('https://api.github.com/user/emails', $accessToken, $headers);
            foreach ($emails as $entry) {
                if (! empty($entry['primary']) && ! empty($entry['verified'])) {
                    $email = strtolower(trim($entry['email']));
                    $verified = true;

                    break;
                }
            }
        }

        if ($email === null) {
            throw new RuntimeException(
                'GitHub did not provide a verified email address. ' .
                'Please add and verify an email in your GitHub account settings.'
            );
        }

        return new OAuthResult(
            provider:       $this->getName(),
            providerUserId: (string) $data['id'],
            email:          $email,
            name:           $data['name'] ?? $data['login'] ?? null,
            avatarUrl:      $data['avatar_url'] ?? null,
            emailVerified:  $verified,
        );
    }
}
