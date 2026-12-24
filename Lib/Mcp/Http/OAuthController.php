<?php

declare(strict_types=1);

namespace Noirapi\Lib\Mcp\Http;

use Noirapi\Config;
use Noirapi\Lib\Attributes\SkipCsrf;
use Noirapi\Lib\Controller;
use Noirapi\Lib\Mcp\OAuth\Authorization;
use Noirapi\Lib\Mcp\OAuth\DeviceAuthorization;
use Noirapi\Lib\Mcp\OAuth\OAuthError;
use Noirapi\Lib\Mcp\OAuth\OAuthServer;
use Noirapi\Lib\Mcp\Server;
use Noirapi\Lib\RateLimit\RateLimit;
use Noirapi\Lib\Response;
use Random\RandomException;
use Tracy\Debugger;

/**
 * The OAuth endpoints of the project's authorization server (OAuthServer): the metadata an app discovers (RFC 9728
 * protected resource, one per resource, RFC 8414 authorization server), dynamic registration (RFC 7591, JSON), the
 * token endpoint, revocation (RFC 7009) and the device authorization endpoint (RFC 8628), all three form-encoded.
 * Rate limits per client IP: `oauth_register` (60 an hour unless the config says otherwise) and, when the config defines
 * it, `oauth_token`, also on the device authorization endpoint. The consent page is the project's own (OAuthServer::authorization()).
 *
 * @psalm-api the router calls it (Routes::register(), Routes::oauth())
 */
#[SkipCsrf]
final class OAuthController extends Controller
{
    /** Bytes of a token, revocation or device request: a few codes and URLs. */
    private const int MAX_FORM = 16_384;

    /**
     * The metadata of the resource at path $resource on the issuer (the default resource without one).
     */
    public function protectedResource(string $resource = ''): Response
    {
        $config = OAuthServer::application()->oauth($this->request);
        $name = $config->resourceAt($resource);
        if ($name === null) {
            return $this->answer(404, ['error' => 'not_found', 'error_description' => 'No such resource']);
        }

        return $this->answer(200, $config->resourceMetadata($name));
    }

    public function authorizationServer(): Response
    {
        return $this->answer(200, OAuthServer::application()->oauth($this->request)->serverMetadata());
    }

    public function register(): Response
    {
        $limited = Server::limited($this->response, 'oauth_register', RateLimit::network($this->request->clientIp));
        if ($limited !== null) {
            return $limited;
        }
        /** @var mixed $metadata the decoded JSON body */
        $metadata = strlen($this->request->body()) > self::MAX_FORM ? null : json_decode($this->request->body(), true);

        try {
            if (! is_array($metadata)) {
                throw new OAuthError('invalid_client_metadata', 'The body must be a JSON object of at most 16 KB');
            }

            return $this->answer(201, OAuthServer::registration($this->request)->register($metadata));
        } catch (OAuthError $e) {
            return $this->failure($e);
        }
    }

    /**
     * @throws RandomException
     */
    public function token(): Response
    {
        $limited = Server::limited($this->response, 'oauth_token', RateLimit::network($this->request->clientIp));
        if ($limited !== null) {
            return $limited;
        }

        try {
            $tokens = OAuthServer::tokens($this->request)->token($this->form(), $this->request->header('Authorization'));

            return $this->answer(200, $tokens)->addHeader('Pragma', 'no-cache');
        } catch (OAuthError $e) {
            return $this->failure($e);
        }
    }

    /**
     * RFC 8628 section 3.1: an app asks for a device code and a user code.
     *
     * @throws RandomException
     */
    public function deviceAuthorization(): Response
    {
        $limited = Server::limited($this->response, 'oauth_token', RateLimit::network($this->request->clientIp));
        if ($limited !== null) {
            return $limited;
        }

        try {
            $app = OAuthServer::application();
            $codes = new DeviceAuthorization($app->oauth($this->request), $app->store())->issue(
                $this->form(),
                $this->request->header('Authorization'),
                $this->request->clientIp,
            );

            return $this->answer(200, $codes)->addHeader('Pragma', 'no-cache');
        } catch (OAuthError $e) {
            return $this->failure($e);
        }
    }

    public function revoke(): Response
    {
        $limited = Server::limited($this->response, 'oauth_token', RateLimit::network($this->request->clientIp));
        if ($limited !== null) {
            return $limited;
        }

        try {
            OAuthServer::tokens($this->request)->revoke($this->form(), $this->request->header('Authorization'));

            return $this->answer(200, []);
        } catch (OAuthError $e) {
            return $this->failure($e);
        }
    }

    /**
     * The form fields, with a repeated `resource` (RFC 8707) as the list PHP's own parsing would cut to its last.
     *
     * @return array<array-key, mixed>
     * @throws OAuthError for a body no such request needs
     */
    private function form(): array
    {
        if (strlen($this->request->body()) > self::MAX_FORM) {
            throw new OAuthError('invalid_request', 'The request is too long', 413);
        }
        $post = $this->request->post;
        $resource = Authorization::query($this->request->body())['resource'] ?? null;

        return is_array($resource) ? ['resource' => $resource] + $post : $post;
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function answer(int $status, array $body): Response
    {
        Debugger::enable(Debugger::Production, Config::getLogs());

        return Server::json($this->response, $status, $body === [] ? ['ok' => true] : $body);
    }

    /** An OAuth error answer (RFC 6749 section 5.2). */
    private function failure(OAuthError $error): Response
    {
        $response = $this->answer($error->status, [
            'error'             => $error->error,
            'error_description' => $error->getMessage(),
        ]);

        return $error->status === 401 ? $response->addHeader('WWW-Authenticate', 'Basic realm="oauth"') : $response;
    }
}
