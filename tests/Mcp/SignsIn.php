<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use Noirapi\Lib\Http\TrustedProxies;
use Noirapi\Lib\Mcp\Mcp;
use Noirapi\Lib\Mcp\OAuth\Authorization;
use Noirapi\Lib\Mcp\OAuth\AuthorizationRequest;
use Noirapi\Lib\Mcp\OAuth\OAuthServer;
use Noirapi\Lib\Mcp\OAuth\Tokens;
use Noirapi\Lib\Request;

/**
 * The OAuth flow for the resource tests: TestApplication with an `api` resource besides MCP, a registered public app
 * and sign-ins with PKCE for chosen resources.
 */
trait SignsIn
{
    private const string VERIFIER = 'a-verifier-of-at-least-forty-three-characters-0123456789';
    private const string MCP = 'https://app.test/mcp';
    private const string API = 'https://app.test/api';

    private TestApplication $app;
    private Request $request;

    private function useApplication(): void
    {
        $this->app = new TestApplication(['api' => '/api/']);
        OAuthServer::use(null);
        Mcp::use($this->app);
        $this->request = Request::fromGlobals(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'app.test',
            'REMOTE_ADDR' => '10.0.0.1'], [], [], [], [], new TrustedProxies());
    }

    /**
     * Signs account $subject in for $resources (scope `tools`): [client_id, the token answer, the checked request].
     *
     * @param list<string> $resources
     * @return array{string, array<string, mixed>, AuthorizationRequest}
     */
    private function signIn(array $resources, string $subject = '1'): array
    {
        [$client, $redirect] = $this->registered();
        $authorization = Mcp::authorization($this->request);
        $query = 'resource=' . implode('&resource=', array_map(urlencode(...), $resources));
        $fields = $resources === [] ? [] : Authorization::query($query);
        $request = $authorization->request($authorization->client($client, $redirect), $fields
            + $this->authorize($client, $redirect));
        parse_str((string) parse_url($authorization->approve($request, $subject), PHP_URL_QUERY), $back);
        $tokens = new Tokens($this->app->oauth($this->request), $this->app->memory);
        $pair = $tokens->token(['grant_type' => 'authorization_code', 'code' => $back['code'], 'client_id' => $client,
            'code_verifier' => self::VERIFIER, 'resource' => $resources], null);

        return [$client, $pair, $request];
    }

    /**
     * A registered public app: [client_id, redirect URI].
     *
     * @return array{string, string}
     */
    private function registered(): array
    {
        $client = Mcp::registration($this->request)->register([
            'redirect_uris' => ['https://client.example/cb'], 'token_endpoint_auth_method' => 'none',
        ]);

        return [(string) $client['client_id'], 'https://client.example/cb'];
    }

    /**
     * @return array<string, string>
     */
    private function authorize(string $client, string $redirect): array
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '=');

        return [
            'response_type' => 'code', 'client_id' => $client, 'redirect_uri' => $redirect,
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 'xyz', 'scope' => 'tools',
        ];
    }
}
