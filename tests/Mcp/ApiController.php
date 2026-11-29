<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use Noirapi\Lib\Attributes\SkipCsrf;
use Noirapi\Lib\Controller;
use Noirapi\Lib\Mcp\OAuth\OAuthServer;
use Noirapi\Lib\Response;

/**
 * A project's API route behind OAuthServer::bearer(), for ResourcesTest.
 */
#[SkipCsrf]
final class ApiController extends Controller
{
    public function profile(): Response
    {
        $bearer = OAuthServer::bearer($this->request, 'api', 'tools');

        return $this->response->setContentType(Response::TYPE_JSON)->setBody([
            'subject' => $bearer->grant->subject,
            'client'  => $bearer->grant->client,
            'account' => $bearer->account->id ?? null,
        ]);
    }

    public function extra(): Response
    {
        OAuthServer::bearer($this->request, 'api', 'extra');

        return $this->response->setBody('extra');
    }
}
