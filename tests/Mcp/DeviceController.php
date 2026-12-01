<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use Noirapi\Lib\Controller;
use Noirapi\Lib\Mcp\OAuth\OAuthError;
use Noirapi\Lib\Mcp\OAuth\OAuthServer;
use Noirapi\Lib\Response;

/**
 * A project's device approval page for DeviceFlowTest: the form posts the user code back, and the signed-in account
 * (here always 1) approves or denies the request. Route checks the CSRF token first when `csrf` is on.
 */
final class DeviceController extends Controller
{
    public function approve(): Response
    {
        return $this->answer(true);
    }

    public function deny(): Response
    {
        return $this->answer(false);
    }

    private function answer(bool $approve): Response
    {
        $devices = OAuthServer::devices($this->request);
        $pending = $devices->pending($this->request, $this->request->post['user_code'] ?? null);
        if ($pending === null) {
            return $this->response->withStatus(404)->setBody('unknown code');
        }

        try {
            $approve ? $devices->approve($this->request, $pending, '1') : $devices->deny($this->request, $pending);
        } catch (OAuthError $e) {
            return $this->response->withStatus($e->status)->setBody($e->error);
        }

        return $this->response->setBody($approve ? 'approved' : 'denied');
    }
}
