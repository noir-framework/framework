<?php

declare(strict_types=1);

namespace Noirapi\Tests\Support;

use Noirapi\Exceptions\LoginException;
use Noirapi\Exceptions\MessageException;
use Noirapi\Exceptions\NotFoundException;
use Noirapi\Exceptions\RestException;
use Noirapi\Lib\Attributes\AutoWire;
use Noirapi\Lib\Controller;
use Noirapi\Lib\Response;

/**
 * Actions for RouteTest.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one action for each kind of answer
 */
final class TestController extends Controller
{
    public function show(string $id): Response
    {
        return $this->response->setBody('id=' . $id);
    }

    public function path(string $path): Response
    {
        return $this->response->setBody($path);
    }

    public function missing(): Response
    {
        throw new NotFoundException('gone');
    }

    public function rest(): Response
    {
        throw new RestException('bad input', 422);
    }

    public function login(): Response
    {
        throw new LoginException('/login', 302);
    }


    /** "none" throws without a code (the default 0). */
    public function loginCode(string $code): Response
    {
        throw $code === 'none' ? new LoginException('/login') : new LoginException('/login', (int) $code);
    }

    public function teapot(): Response
    {
        throw new MessageException('teapot', 418);
    }

    public function teapotHtml(): Response
    {
        throw new MessageException('no <b>tea</b>', 418);
    }

    public function fileThenError(): Response
    {
        $this->response->sendFile(__FILE__);

        throw new RestException('no', 403);
    }

    #[AutoWire([self::class, 'unused'])]
    public function color(Color $color): Response
    {
        return $this->response->setBody($color->value);
    }

    #[AutoWire([self::class, 'unused'])]
    public function priority(Priority $priority): Response
    {
        return $this->response->setBody($priority->name);
    }

    public static function unused(mixed $value): mixed
    {
        return $value;
    }
}
