<?php

/**
 * @noinspection PhpUndefinedNamespaceInspection
 * @noinspection PhpUndefinedClassInspection
 * @noinspection PhpMultipleClassDeclarationsInspection
 */

declare(strict_types=1);

namespace Noirapi\Lib;

use App\Controllers\Errors as AppErrors;
use App\Lib\ErrorHandler as AppErrorHandler;
use App\Route as AppRoute;
use BackedEnum;
use FastRoute\Dispatcher;
use Noirapi\Config;
use Noirapi\Exceptions\ConfigException;
use Noirapi\Exceptions\InternalServerError;
use Noirapi\Exceptions\LoginException;
use Noirapi\Exceptions\MessageException;
use Noirapi\Exceptions\NotFoundException;
use Noirapi\Exceptions\RestException;
use Noirapi\Exceptions\TooManyRequestsException;
use Noirapi\Helpers\MessageType;
use Noirapi\Helpers\Utils;
use Noirapi\Lib\Attributes\AutoWire;
use Noirapi\Lib\Attributes\NotFound;
use Noirapi\Lib\Attributes\RateLimited;
use Noirapi\Lib\Attributes\SkipCsrf;
use Noirapi\Lib\Http\TrustedHosts;
use Noirapi\Lib\RateLimit\RateLimit;
use Noirapi\Lib\Routing\Url;
use Noirapi\Lib\Security\Csrf;
use Noirapi\Lib\Security\SecurityHeaders;
use Noirapi\Lib\Tracy\GenericPanel;
use ReflectionClass;
use ReflectionEnum;
use ReflectionException;
use ReflectionMethod;
use ReflectionParameter;
use Swoole\Http\Server;
use Throwable;
use Tracy\Debugger;
use Tracy\ILogger;
use ReflectionNamedType;

use function strlen;

/**
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") this is the framework's
 * central dispatcher - matching a request to a controller method necessarily
 * touches routing, reflection, the DI attributes, and every exception type
 * a controller can throw.
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity") same rationale as above.
 */
class Route
{
    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    private Request $request;
    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    private Response $response;
    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    private array $server;

    /**
     * @param array $server
     * @param array $get
     * @param array $post
     * @param array $files
     * @param array $cookies
     * @return self
     */
    public static function fromGlobals(array $server, array $get, array $post, array $files, array $cookies): self
    {
        $self = new self();

        $self->request = Request::fromGlobals($server, $get, $post, $files, $cookies);
        $self->server = $server;

        return $self;
    }

    /**
     * @param array $server
     * @param array $get
     * @param array $post
     * @param array $files
     * @param array $cookies
     * @return self
     * @psalm-suppress PossiblyUnusedMethod
     */
    public static function fromSwoole(array $server, array $get, array $post, array $files, array $cookies): self
    {
        $self = new self();
        $self->request = Request::fromSwoole($server, $get, $post, $files, $cookies);
        $self->server = Request::swooleUpperCase($server);

        return $self;
    }

    /**
     * @param Server $server
     * @return void
     * @noinspection PhpUndefinedClassInspection
     * @psalm-suppress PossiblyUnusedMethod
     * @psalm-suppress UndefinedClass
     */
    public function setSwoole(Server $server): void
    {
        $this->request->swoole = $server;
    }

    /**
     * @return Response
     * @throws Throwable
     */
    public function serve(): Response
    {
        $dev = $this->isDevRequest();

        $this->response = new Response();
        SecurityHeaders::reset();

        if (TrustedHosts::fromConfig()->allows($this->request->hostname)) {
            $this->dispatch($dev);
        } else {
            $this->response->withStatus(400)->setContentType(Response::TYPE_TEXT)->setBody('Unknown host');
        }

        if (SecurityHeaders::enabled()) {
            SecurityHeaders::apply($this->response, $this->request->https);
        }

        return $this->response;
    }

    /**
     * Strips the language prefix and dispatches the request, setting $this->response.
     *
     * @param bool $dev
     * @return void
     * @throws Throwable
     */
    private function dispatch(bool $dev): void
    {

        $route = new AppRoute();

        $pos = strpos($this->request->uri, '?');
        $rawPath = $pos !== false ? substr($this->request->uri, 0, $pos) : $this->request->uri;
        // The only place the path is decoded: Request::$uri stays as sent.
        $uri = rawurldecode($rawPath);

        $languages = Config::get('languages') ?? [];
        $uri = $this->stripLanguageFromUri($uri, $languages);
        Url::setContext($this->request->language, $this->request->baseUrl());

        if (preg_match('/[\x00-\x1F\x7F]/', $uri) === 1) {
            // not taken out: the web server's rules saw another path than the one that would be served
            $this->response = self::handleErrors(404, '404 Not found', $this);

            return;
        }

        /** @psalm-suppress RedundantCondition */
        if ($this->request->language === null && ! empty($languages)) {
            $this->redirectToDetectedLanguage($rawPath, $languages, $dev);

            return;
        }

        $this->request->url_no_lang = $uri;

        $this->request->route = $route->process($this->request->method, $uri);

        switch ($this->request->route[0]) {
            case Dispatcher::FOUND:
                $this->request->controller = Utils::getClassName($this->request->route[1][0]);
                $this->request->function = $this->request->route[1][1];
                $this->dispatchFoundRoute();

                break;

            case Dispatcher::NOT_FOUND:
                $this->response = self::handleErrors(404, '404 Not found', $this);

                break;

            case Dispatcher::METHOD_NOT_ALLOWED:
                $this->response = self::handleErrors(405, '405 Method not allowed', $this);

                break;

            default:
                $this->response = self::handleErrors(500, 'Internal server error', $this);
        }
    }

    /**
     * @return bool
     */
    private function isDevRequest(): bool
    {
        return Config::isDev($this->request->clientIp);
    }

    /**
     * If $uri starts with a known language code, records it on the request and
     * strips it from the returned uri.
     *
     * @param string $uri
     * @param array $languages
     * @return string
     */
    private function stripLanguageFromUri(string $uri, array $languages): string
    {
        foreach (array_keys($languages) as $code) {
            // Condition like /en,
            if ($uri === '/' . $code) {
                $this->request->language = $code;

                return '/';
            }

            // Condition like /en/
            if (str_starts_with($uri, '/' . $code . '/')) {
                $this->request->language = $code;

                return substr($uri, strlen($code) + 1);
            }
        }

        return $uri;
    }

    /**
     * Detects the visitor's preferred language and redirects to the
     * language-prefixed uri, mutating $this->response.
     *
     * @param string $uri the path as sent (still URL-encoded)
     * @param array $languages
     * @param bool $dev
     * @return void
     */
    private function redirectToDetectedLanguage(string $uri, array $languages, bool $dev): void
    {
        $detected = null;
        $detector = Config::get('language_detector');
        if ($detector !== null && class_exists($detector)) {
            $detected = new $detector()->detect($this->request->clientIp);
            if ($detected !== null && ! isset($languages[$detected])) {
                $detected = null;
            }
        }

        // only a configured language: any other prefix would be redirected again, without end
        $default = Config::get('default_language') ?? 'en';
        $language = $detected ?? (isset($languages[$default]) ? $default : array_key_first($languages));

        $this->redirect('/' . $language . $uri, 307);

        if ($dev) {
            self::handleRouteUrlDebugBar($this->request, $this->response, $this->server);
        }
    }

    /**
     * Instantiates the matched controller, resolves #[AutoWire] parameters and
     * invokes the matched method, mutating $this->response on the way. Split
     * out of serve() to keep the dispatcher's own complexity manageable.
     *
     * @return void
     * @throws Throwable
     */
    private function dispatchFoundRoute(): void
    {
        try {
            /** @var Controller $controller */
            $controller = new $this->request->route[1][0]($this->request, $this->response, $this->server);
            $method = $this->request->route[1][1];
            $args = $this->request->route[2];

            $reflection = new ReflectionMethod($controller, $method);

            $this->verifyCsrf($controller, $reflection);
            $this->applyRateLimits($controller, $reflection);

            $realArgs = [];
            if (count($reflection->getAttributes()) > 0) {
                $realArgs = $this->resolveAutoWiredArgs($reflection, $controller, $args);
                if ($realArgs === false) {
                    return;
                }
            }

            $controller->$method(...array_merge($args, $realArgs));
        } catch (Throwable $exception) {
            $this->handleException($exception);
        }
    }

    /**
     * Maps what a controller threw to the response.
     *
     * @param Throwable $exception
     * @return void
     */
    private function handleException(Throwable $exception): void
    {
        $this->response->withoutFile();

        if ($exception instanceof LoginException) {
            self::loginResponse($exception, $this->response);
        } elseif ($exception instanceof TooManyRequestsException) {
            $this->tooManyRequests($exception);
        } elseif ($exception instanceof RestException) {
            $this->response->withStatus($exception->getCode())
                ->setContentType(Response::TYPE_JSON)
                ->setBody($exception->getMessage());
            foreach ($exception->headers() as $name => $value) {
                $this->response->addHeader($name, $value);
            }
        } elseif ($exception instanceof MessageException) {
            $this->response->withStatus($exception->getCode())
                ->setBody(self::plain($exception->getMessage(), $this->response));
        } elseif ($exception instanceof InternalServerError) {
            $this->response = self::handleErrors(500, $exception->getMessage() ?: 'Internal server error', $this);
        } elseif ($exception instanceof NotFoundException) {
            $this->response = self::handleErrors(404, $exception->getMessage() ?: '404 Not found', $this);
        } else {
            $this->response = ExceptionRenderer::render($exception, $this->response);
        }
    }

    /**
     * With `csrf` enabled, rejects state-changing requests that are cross-site or lack the
     * session's token, unless the action or its controller has #[SkipCsrf]. Runs after the
     * controller is built, because apps start the session in their base controller.
     *
     * @param Controller $controller
     * @param ReflectionMethod $reflection
     * @return void
     * @throws LoginException redirect back with a flash message (regular requests)
     * @throws RestException 403 JSON (AJAX / JSON requests)
     */
    private function verifyCsrf(Controller $controller, ReflectionMethod $reflection): void
    {
        if (
            ! Csrf::enabled()
            || $reflection->getAttributes(SkipCsrf::class) !== []
            || $reflection->getDeclaringClass()->getAttributes(SkipCsrf::class) !== []
        ) {
            return;
        }

        if (Csrf::check($this->request)) {
            // Keep the token out of what nette/schema structures validate.
            unset($this->request->post[Csrf::FIELD]);
            $this->request->csrfVerified = true;

            return;
        }

        if ($this->request->ajax || $this->request->wantsJson() || $this->request->isJson()) {
            throw new RestException((string) json_encode(['ok' => false, 'error' => 'csrf']), 403);
        }

        $controller->message('Your session expired, please try again', MessageType::Warning);

        throw new LoginException($controller->refererLocation(), 302);
    }

    /**
     * Enforces #[RateLimited] on the action and its controller, adding the X-RateLimit-*
     * headers of the last limit checked. For an inherited action, the limits of the controller that was routed to
     * and of its parents up to the class with the action all apply, each once.
     *
     * @param Controller $controller
     * @param ReflectionMethod $reflection
     * @return void
     * @throws TooManyRequestsException
     * @throws ConfigException
     */
    private function applyRateLimits(Controller $controller, ReflectionMethod $reflection): void
    {
        $limits = [];
        $class = new ReflectionClass($controller);
        do {
            foreach ($class->getAttributes(RateLimited::class) as $attribute) {
                $limit = $attribute->newInstance();
                $limits[$limit->name . '|' . $limit->key] ??= $limit;
            }
            $declaring = $class->name === $reflection->class;
            $class = $class->getParentClass();
        } while (! $declaring && $class !== false);

        foreach ($reflection->getAttributes(RateLimited::class) as $attribute) {
            $limits[] = $attribute->newInstance();
        }

        foreach ($limits as $limit) {
            $client = RateLimit::network($this->request->clientIp);
            $key = match ($limit->key) {
                RateLimited::KEY_ROUTE => $client . '|' . $reflection->class . '::' . $reflection->name,
                // a session made just now has no past: without a cookie, each request would get a limit of its own
                RateLimited::KEY_SESSION => $this->request->getCookie((string) session_name()) === session_id()
                    ? (string) session_id() : $client,
                default => $client,
            };

            foreach (RateLimit::for($limit->name)->check($key)->headers() as $name => $value) {
                $this->response->addHeader($name, $value);
            }
        }
    }

    /**
     * 429 with Retry-After; JSON for AJAX / JSON clients.
     *
     * @param TooManyRequestsException $exception
     * @return void
     */
    private function tooManyRequests(TooManyRequestsException $exception): void
    {
        $this->response->withStatus(429);

        foreach ($exception->result->headers() as $name => $value) {
            $this->response->addHeader($name, $value);
        }

        if ($this->request->ajax || $this->request->wantsJson() || $this->request->isJson()) {
            $this->response->setContentType(Response::TYPE_JSON)->setBody([
                'ok' => false,
                'error' => 'rate_limit',
                'retry_after' => $exception->result->retryAfter(),
            ]);

            return;
        }

        $this->response->setContentType(Response::TYPE_TEXT)->setBody($exception->getMessage());
    }

    /**
     * Resolves #[AutoWire] parameters for the matched controller method against
     * the route's $args, mutating both $args (consumed keys removed) and
     * $this->response (on failure). Returns the resolved args keyed by
     * parameter name, or false if resolution failed and the caller must abort
     * (the response has already been set to an error state).
     *
     * @param ReflectionMethod $reflection
     * @param Controller $controller
     * @param array $args
     * @return array|false
     * @throws ReflectionException
     */
    private function resolveAutoWiredArgs(ReflectionMethod $reflection, Controller $controller, array &$args): array|false
    {
        $realArgs = [];
        $parameters = $reflection->getParameters();

        if (isset($reflection->getAttributes(NotFound::class)[0])) {
            $message = $reflection->getAttributes(NotFound::class)[0]->newInstance();
        } else {
            $message = null;
        }

        foreach ($reflection->getAttributes(AutoWire::class) as $attribute) {
            /**
             * @var AutoWire $instance
             * @psalm-suppress UnnecessaryVarAnnotation
             */
            $instance = $attribute->newInstance();
            $param = array_shift($parameters);

            // If the parameter is not a built-in type, we will try to resolve it
            $paramType = $param->getType();
            if (! $paramType instanceof ReflectionNamedType || $paramType->isBuiltin()) {
                continue;
            }

            $type = $paramType->getName();
            $typeReflection = new ReflectionClass($type);

            foreach ($args as $key => $value) {
                $key_modified = str_ends_with($key, '_id') ? substr($key, 0, -3) : $key;
                if ($param->getName() !== $key_modified) {
                    continue;
                }

                $resolved = $this->resolveAutoWiredValue($param, $type, $typeReflection, $instance, $value, $controller);
                if ($resolved['status'] === 'skip') {
                    continue;
                }

                if ($resolved['status'] === 'not_found') {
                    $this->abortAutoWire($controller, $message);

                    return false;
                }

                unset($args[$key]);
                $realArgs[$param->getName()] = $resolved['value'];
            }
        }

        return $realArgs;
    }

    /**
     * Resolves a single #[AutoWire] parameter's value, either from a backed
     * enum or via the attribute's configured callable.
     *
     * @param ReflectionParameter $param
     * @param string $type
     * @param ReflectionClass $typeReflection
     * @param AutoWire $instance
     * @param mixed $value
     * @param Controller $controller
     *
     * @return array{status: 'ok'|'skip'|'not_found', value?: mixed}
     *
     * @psalm-suppress MissingPureAnnotation this calls into arbitrary model/
     * callable code via $controller->model and call_user_func(), which is not
     * pure by definition.
     */
    private function resolveAutoWiredValue(
        ReflectionParameter $param,
        string $type,
        ReflectionClass $typeReflection,
        AutoWire $instance,
        mixed $value,
        Controller $controller,
    ): array {
        if ($typeReflection->isEnum() && $typeReflection->implementsInterface(BackedEnum::class)) {
            /** @noinspection PhpUndefinedMethodInspection */
            $isInt = (string) new ReflectionEnum($type)->getBackingType() === 'int';
            $backing = $isInt ? filter_var($value, FILTER_VALIDATE_INT) : $value;
            $result = $backing === false ? null : $type::tryFrom($backing);

            return $result === null ? ['status' => 'not_found'] : ['status' => 'ok', 'value' => $result];
        }

        if (is_string($instance->callable)) {
            $result = $controller->model?->{$instance->callable}($value);
        } elseif (is_array($instance->callable)) {
            $result = call_user_func($instance->callable, $value);
        } else {
            return ['status' => 'skip'];
        }

        if ($result === null && ! $param->allowsNull()) {
            return ['status' => 'not_found'];
        }

        return ['status' => 'ok', 'value' => $result];
    }

    /**
     * A LoginException as a response: code 403 is a JSON {"forward": <location>} for AJAX callers, a redirect code
     * (301, 302, 303, 307, 308) redirects with it, and anything else (the default code 0 included) redirects with 302.
     */
    private static function loginResponse(LoginException $exception, Response $response): Response
    {
        $code = $exception->getCode();
        if ($code === 403) {
            return $response->withStatus(403)
                ->setContentType(Response::TYPE_JSON)
                ->setBody(['forward' => $exception->getMessage()]);
        }

        return $response->withStatus(in_array($code, [301, 302, 303, 307, 308], true) ? $code : 302)
            ->withLocation($exception->getMessage());
    }

    /**
     * @param Controller $controller
     * @param mixed $message #[NotFound] attribute instance, or null
     * @return void
     */
    private function abortAutoWire(Controller $controller, mixed $message): void
    {
        $controller->message($message !== null ? $message->message : 'Not Found', 'danger'); //phpcs:ignore
        $this->response->withStatus($message !== null ? $message->status : 302)
            ->withLocation($controller->refererLocation());
    }

    /**
     * @param int $status_code
     * @param string $defaultText
     * @param Route $instance
     * @return Response
     */
    private static function handleErrors(int $status_code, string $defaultText, self $instance): Response
    {

        /** @psalm-suppress UndefinedClass */
        /** @noinspection PhpFullyQualifiedNameUsageInspection */
        if (class_exists(AppErrorHandler::class)) {
            try {
                /** @noinspection PhpFullyQualifiedNameUsageInspection */
                return AppErrorHandler::handle($status_code, $defaultText, $instance);
            } catch (Throwable $e) {
                Debugger::log($e, ILogger::EXCEPTION);
            }
        } else {
            $function = 'e' . $status_code;

            /** @psalm-suppress UndefinedClass */
            /** @noinspection PhpFullyQualifiedNameUsageInspection */
            if (class_exists(AppErrors::class) && method_exists(AppErrors::class, $function)) { // phpcs:ignore
                $instance->request->controller = 'Errors';
                $instance->request->function = $function;

                try {
                    /** @noinspection PhpFullyQualifiedNameUsageInspection */
                    /** @noinspection PhpParenthesesCanBeOmittedForNewCallInspection */
                    return (new AppErrors($instance->request, $instance->response, $instance->server))->$function(); // phpcs:ignore
                } catch (LoginException $e) {
                    return self::loginResponse($e, new Response());
                } catch (Throwable $e) {
                    Debugger::log($e, ILogger::EXCEPTION);
                }
            }
        }

        $response = new Response();
        $response->setBody(self::plain($defaultText, $response));
        $response->withStatus($status_code);

        return $response;
    }

    /**
     * An exception's message as the body of $response: it may repeat what the visitor sent, so not as HTML.
     *
     * @psalm-pure
     */
    private static function plain(string $message, Response $response): string
    {
        return $response->getContentType() === Response::TYPE_HTML
            ? htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $message;
    }

    /**
     * @return Response
     * @noinspection PhpUnused
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function getResponse(): Response
    {
        return $this->response;
    }

    /**
     * @return Request
     * @noinspection PhpUnused
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function getRequest(): Request
    {
        return $this->request;
    }

    /**
     * @return array
     * @noinspection PhpUnused
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function getServer(): array
    {
        return $this->server;
    }

    /**
     * @param string $location
     * @param int $status
     *
     * @return void
     */
    private function redirect(string $location, int $status = 302): void
    {

        // Attach get to current future location
        if (! empty($this->request->get)) {
            $location .= '?' . http_build_query($this->request->get);
        }

        $this->response->withLocation($location)->withStatus($status);
    }

    /**
     * @param Request $request
     * @param Response $response
     * @param array $server
     * @return void
     */
    public static function handleRouteUrlDebugBar(Request $request, Response $response, array $server): void
    {

        /** @noinspection HttpUrlsUsage */
        $host = ($request->https ? 'https://' : 'http://') . Config::$config;

        $urls = [];
        $urls['uri'] = $host . $request->uri;

        $ref = $server[ 'HTTP_REFERER' ] ?? '';

        // An empty or relative referer is shown on this host; an absolute one as it is.
        $urls['ref'] = str_starts_with($ref, 'http') ? $ref : $host . $ref;

        $location = $response->getLocation();
        if ($location !== null) {
            if (str_starts_with($location, 'http')) {
                $urls['fwd'] = $location;
            } else {
                $urls['fwd'] = $host . $location;
            }
        }

        $panel = new GenericPanel('url', $urls);
        Debugger::getBar()->addPanel($panel);
    }
}
