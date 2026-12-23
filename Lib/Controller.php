<?php

/**
 * @noinspection PhpUndefinedNamespaceInspection
 * @noinspection PhpUndefinedClassInspection
 * @noinspection PhpParamsInspection
 */

declare(strict_types=1);

namespace Noirapi\Lib;

use Laminas\Permissions\Acl\Acl;
use Noirapi\Config;
use Noirapi\Exceptions\LoginException;
use Noirapi\Exceptions\MessageException;
use Noirapi\Exceptions\UnableToForwardException;
use Noirapi\Helpers\Message;
use Noirapi\Helpers\MessageType;
use Noirapi\Helpers\RestMessage;
use Noirapi\Helpers\Utils;
use Noirapi\Lib\RateLimit\Limiter;
use Noirapi\Lib\Routing\Url;
use Noirapi\Lib\Security\MessageLink;
use Noirapi\Lib\Tracy\GenericPanel;
use Noirapi\Lib\Tracy\PDOBarPanel;
use Throwable;
use Tracy\Debugger;

use function strlen;

/**
 * @psalm-api
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") this is the base controller
 * every app controller extends; it's the intended integration point between
 * the request lifecycle, model resolution, view rendering, and auth/session
 * handling, so touching most of the framework's public surface is its job.
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity") same rationale as above.
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") the redirects, statuses and access checks app controllers call.
 */
class Controller
{
    public Request $request;
    public Response $response;
    public array $server;
    //phpcs:disable
    public ?Model $model = null {
        get => $this->model ??= $this->resolveModel();
        set {
            $this->model = $value;
        }
    }
    //phpcs:enable
    public ?View $view = null;
    public ?bool $dev = null;
    public static array $panels = [];
    protected const string MODEL_PATH = 'App\\Models\\';

    /**
     * Controller constructor.
     * @param Request $request
     * @param Response $response
     * @param array $server
     */
    public function __construct(Request $request, Response $response, array $server)
    {
        $this->request = $request;
        $this->response = $response;
        $this->server = $server;

        if ($this->dev === null) {
            $this->dev = Config::isDev($this->request->clientIp);
        }

        // We need this when we are moving across domains
        $message = MessageLink::read($this->request->get, $this->ownHost());
        if ($message !== null) {
            $this->message($message);
        }
    }

    /**
     * The host the request came to, with its port when the client named one.
     *
     * @psalm-mutation-free
     */
    private function ownHost(): string
    {
        $host = isset($this->request->hostname) ? $this->request->hostname : ($this->server['HTTP_HOST'] ?? null);

        return is_string($host) ? $host : '';
    }

    protected function resolveModel(): ?Model
    {
        $drivers = Config::get('db');
        if ($drivers === null) {
            return null;
        }
        $driver = array_key_first($drivers);
        $params = $drivers[$driver];
        $class = static::MODEL_PATH . Utils::getClassName($this::class);
        if (class_exists($class) && is_subclass_of($class, Model::class)) {
            return new $class($driver, $params);
        }

        return new Model($driver, $params);
    }

    public function __destruct()
    {
        if ($this->dev) {
            //PDO Panel must take into account all the created PDO connections, this can be done at destruction time
            $data = Model::tracyGetPdo();
            if (count($data) > 0) {
                $panel = new PDOBarPanel($data);
                Model::flushPdoCache();
                Debugger::getBar()->addPanel($panel);
            }
            Route::handleRouteUrlDebugBar($this->request, $this->response, $this->server);

            if (Limiter::$recent !== []) {
                $limits = [];
                foreach (Limiter::$recent as $index => $result) {
                    $limits[$index . ' ' . $result->limiter . ' ' . $result->key] = $result->blocked
                        ? 'blocked for ' . $result->retryAfter() . 's'
                        : $result->remaining . '/' . $result->limit . ($result->allowed ? '' : ' (refused)');
                }
                Debugger::getBar()->addPanel(new GenericPanel('rate limits', $limits));
                Limiter::$recent = [];
            }
        }
    }

    /**
     * @param string|null $location
     * @param int $status
     * @param bool $skip_lang
     *
     * @return Response
     *
     * @throws UnableToForwardException
     *
     * @psalm-suppress MissingPureAnnotation Psalm and PHPStan disagree on the purity
     * of Response method calls; leaving unannotated satisfies both.
     */
    public function forward(?string $location = null, int $status = 302, bool $skip_lang = false): Response
    {
        if ($status !== 302 && $status !== 301) {
            throw new UnableToForwardException('Unable to forward with status code: ' . $status);
        }

        if ($location === null) {
            $location = $this->referer();
        }

        return $this->response->withStatus($status)
            ->withLocation($skip_lang ? $location : $this->withLanguage($location));
    }

    /**
     * Back to the referring page of this site, in the visitor's language: referer() as a complete location.
     *
     * @psalm-suppress MissingPureAnnotation Psalm and PHPStan disagree on the purity
     * of Config::get(); leaving unannotated satisfies both.
     */
    public function refererLocation(): string
    {
        return $this->withLanguage($this->referer());
    }

    /**
     * A path with the current language in front, unless it has it already.
     *
     * @psalm-mutation-free
     */
    private function withLanguage(string $location): string
    {
        $prefix = '/' . ($this->request->language ?? '');
        if ($prefix === '/' || ! str_starts_with($location, '/') || $location === $prefix) {
            return $location;
        }
        if (str_starts_with($location, $prefix . '/') || str_starts_with($location, $prefix . '?')) {
            return $location;
        }

        return $location === '/' ? $prefix : $prefix . $location;
    }

    /**
     * $path as a path on this host: a browser reads one that starts with `//` or `/\` as another host's URL.
     *
     * @psalm-pure
     */
    private static function localPath(string $path): string
    {
        return preg_replace('#^[/\\\\]{2,}#', '/', $path) ?? '/';
    }

    /**
     * Redirects to a named route (see Noirapi\Lib\Routing\Url::to()); the language prefix is
     * added by Url.
     *
     * @param string $name
     * @param array<string, mixed> $params
     * @param array<string, mixed> $query
     * @param int $status
     * @return Response
     * @throws UnableToForwardException
     */
    public function forwardTo(string $name, array $params = [], array $query = [], int $status = 302): Response
    {
        return $this->forward(Url::to($name, $params, $query), $status, true);
    }

    /**
     * @return Response
     *
     * @noinspection PhpUnused
     *
     * @psalm-suppress PossiblyUnusedMethod
     *
     * @SuppressWarnings("PHPMD.ShortMethodName") public API the apps call as $this->ok().
     */
    public function ok(): Response
    {
        return $this->response->withStatus(200);
    }

    /**
     * @return Response
     *
     * @noinspection PhpUnused
     *
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function notFound(): Response
    {
        return $this->response->withStatus(404);
    }

    /**
     * @return Response
     *
     * @noinspection PhpUnused
     *
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function internalServerError(): Response
    {
        return $this->response->withStatus(500);
    }

    /**
     * @param string|Message $text
     * @param string|MessageType|null $type
     * @param string|null $translation_key
     * @param mixed ...$translation_args
     * @return $this
     */
    public function message(string|Message $text, string|MessageType|null $type = null, ?string $translation_key = null, ...$translation_args): self //phpcs:ignore
    {
        Session::remove('message');

        if ($translation_key !== null || $this->view !== null) {
            try {
                if ($text instanceof Message) {
                    $text->message = $this->view?->translator
                        ->translate($text->message, $translation_key, ...$translation_args);
                } else {
                    $text = Message::new($this->view?->translator
                        ->translate($text, $translation_key, ...$translation_args), $type ?? MessageType::Danger);
                }
            } catch (Throwable) {
                // Do nothing
            }
        }

        if ($text instanceof Message) {
            Session::set('message', null, $text);
        } else {
            Session::set('message', null, Message::new($text, $type ?? MessageType::Danger));
        }

        if ($this->dev) {
            $trace = debug_backtrace();
            $caller = array_shift($trace);

            $this->response->initiator_class = $caller['class'] ?? null;
            $this->response->initiator_method = $caller['function'] ?? null;
            $this->response->initiator_line = $caller['line'] ?? null;
        }

        return $this;
    }

    /**
     * @param bool $same_domain
     *
     * @return string
     *
     * @noinspection PhpUnused
     *
     * @psalm-suppress MissingPureAnnotation Psalm and PHPStan disagree on the purity
     * of Config::get(); leaving unannotated satisfies both.
     */
    public function referer(bool $same_domain = true): string
    {
        if (! isset($this->server['HTTP_REFERER'])) {
            return '/';
        }

        $url = str_replace('@', '', (string) $this->server['HTTP_REFERER']);
        if (empty($url)) {
            return '/';
        }

        $clean = preg_replace('/[\x00-\x1F\x7F\s]/', '', $url) ?? '';
        if ($clean === '') {
            return '/';
        }

        $parsed = parse_url($clean);
        if ($parsed === false) {
            return '/';
        }

        if (! isset($parsed['host'])) {
            return self::localPath($clean);
        }

        if ($this->isOwnOrigin($parsed)) {
            return $this->refererSameDomainPath($parsed);
        }

        if ($same_domain) {
            return '/';
        }

        return $this->refererCrossDomainUrl($parsed);
    }

    /**
     * Whether the referer is on this request's host and port. Hosts compare case-insensitively; a missing port is
     * the default port of the referer's scheme on both sides, so `localhost:8000` matches
     * `http://localhost:8000/x` and `example.com` matches `https://example.com/x` or `https://example.com:443/x`.
     * The scheme itself is not compared: behind a TLS-terminating proxy that is not in trusted_proxies the
     * request looks like plain HTTP while the browser's referer is https, and the result is a path on this host
     * either way.
     *
     * @param array{host: string, scheme?: string, port?: int, ...} $parsed
     *
     * @psalm-mutation-free
     */
    private function isOwnOrigin(array $parsed): bool
    {
        // Request::$hostname honours X-Forwarded-Host from trusted proxies; a Request built by hand may lack it.
        $ours = $this->ownHost();
        [$host, $port] = self::splitHostPort($ours);
        if ($host === '' || strcasecmp($host, $parsed['host']) !== 0) {
            return false;
        }

        $default = match (strtolower($parsed['scheme'] ?? '')) {
            'http' => 80,
            'https' => 443,
            default => null,
        };

        return ($parsed['port'] ?? $default) === ($port ?? $default);
    }

    /**
     * Splits a Host header value (`example.com`, `example.com:8000`, `[::1]:8000`) into host and port.
     *
     * @return array{0: string, 1: int|null} ['', null] when it is not a host
     *
     * @psalm-pure
     */
    private static function splitHostPort(string $value): array
    {
        if (preg_match('/^(\[[0-9A-Fa-f:.]+\]|[^:\[\]]+)(?::(\d{1,5}))?$/', $value, $match) !== 1) {
            return ['', null];
        }

        return [$match[1], isset($match[2]) ? (int) $match[2] : null];
    }

    /**
     * The referer's host matches ours - strip/rewrite the language prefix and
     * return a same-origin path.
     *
     * @param array $parsed
     *
     * @return string
     *
     * @psalm-suppress MissingPureAnnotation Psalm and PHPStan disagree on the purity
     * of Config::get(); leaving unannotated satisfies both.
     */
    private function refererSameDomainPath(array $parsed): string
    {
        $parsed['path'] = $parsed['path'] ?? '/';

        foreach (array_keys(Config::get('languages') ?? []) as $code) {
            // Condition like /en
            if ($parsed['path'] === '/' . $code) {
                return '/' . $code;
            }
            // Condition like /en/
            if (str_starts_with($parsed['path'], '/' . $code . '/')) {
                $path = substr($parsed['path'], strlen($code) + 1);

                return self::localPath($path) . (! isset($parsed['query']) ? '' : '?' . ($parsed['query']));
            }
        }

        return ($this->request->language === null ? '' : '/' . $this->request->language) . self::localPath($parsed['path']) . (! isset($parsed['query']) ? '' : '?' . ($parsed['query'])); //phpcs:ignore
    }

    /**
     * The referer is on a different host - validate it and return it as an
     * absolute URL, or '/' if it doesn't look like a real URL.
     *
     * @param array $parsed
     *
     * @return string
     *
     * @psalm-suppress MissingPureAnnotation Psalm and PHPStan disagree on the purity
     * of filter_var(); leaving unannotated satisfies both.
     *
     * @noinspection UnknownInspectionInspection
     *
     * @psalm-pure
     */
    private function refererCrossDomainUrl(array $parsed): string
    {
        if (! isset($parsed['scheme']) || ($parsed['scheme'] !== 'http' && $parsed['scheme'] !== 'https')) {
            return '/';
        }

        $parsed['path'] = $parsed['path'] ?? '/';

        /** @noinspection BypassedUrlValidationInspection */
        if (! filter_var($parsed['scheme'] . '://' . $parsed['host'] . $parsed['path'] . '?' . ($parsed['query'] ?? ''), FILTER_VALIDATE_URL)) { //phpcs:ignore
            return '/';
        }

        $origin = $parsed['scheme'] . '://' . $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
        if (isset($parsed['query'])) {
            return $origin . $parsed['path'] . '?' . $parsed['query'];
        }

        return $origin . $parsed['path'];
    }

    /**
     * @param bool $status
     * @param object|array|string $message
     * @param string|null $next
     * @param string|null $message_tag
     * @return Response
     * @noinspection PhpUnused
     */
    public function restMessage(bool $status, object|array|string $message, ?string $next = null, ?string $message_tag = null): Response //phpcs:ignore
    {
        return $this->response->setBody(
            RestMessage::new(
                success: $status,
                message: $message instanceof Message ? $message->message : $message,
                next: $next,
                message_tag: $message_tag
            )
        );
    }

    /**
     * @param Acl $acl
     * @param string $return_path
     * @param int $status_code 302 by default: a 301 is cached by browsers, which would keep
     *                         redirecting the page even after the user has logged in.
     * @return void
     * @throws LoginException
     * @throws MessageException
     * @noinspection PhpUnused
     */
    public function hasResource(Acl $acl, string $return_path = '/', int $status_code = 302): void
    {
        if (! $acl->hasResource(static::class)) {
            if ($this->request->ajax) {
                throw new MessageException('Page not Found', 404);
            }

            $this->message('Page not found', MessageType::Danger);

            throw new LoginException($return_path, $status_code);
        }
    }

    /**
     * @param Acl $acl
     * @param string $return_path
     * @param int $status_code 302 by default: a 301 is cached by browsers, which would keep
     *                         redirecting the page even after the user has logged in.
     * @return void
     * @throws LoginException
     * @throws MessageException
     * @noinspection PhpUnused
     */
    public function isAllowed(Acl $acl, string $return_path = '/', int $status_code = 302): void
    {
        if (! $acl->isAllowed($this->request->role, static::class)) {
            if ($this->request->ajax) {
                throw new MessageException('Please Login', 403);
            }

            if ($this->request->method === 'POST') {
                $login = $this->referer();
            } else {
                $login = self::localPath($this->request->uri);
            }

            Session::set('return', null, $login);

            $this->message('Please login', 'success');

            throw new LoginException($return_path, $status_code);
        }
    }
}
