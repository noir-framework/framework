<?php

declare(strict_types=1);

namespace Noirapi\Tests\LatteLint\Fixtures\Checker;

use Noirapi\Lib\Controller;
use Noirapi\Lib\Response;

/**
 * One action for each way of passing variables that CheckerTest has a template for.
 */
class Lintshop extends Controller
{
    public function index(): Response
    {
        return $this->view->display(['items' => [], 'map' => [], 'shape' => []]);
    }

    public function dynamic(): Response
    {
        $data = ['a' => 1];

        return $this->view->display($data);
    }

    public function merged(): Response
    {
        return $this->view->display(['a' => 1, ...$this->more()]);
    }

    public function other(): Response
    {
        $this->view->setTemplate('list', 'admin');

        return $this->view->display(['z' => 1]);
    }

    public function list(): Response
    {
        return $this->view->display(['items' => []]);
    }

    public function added(): Response
    {
        $this->view->addParam('extra', 1);

        return $this->view->display(['items' => []]);
    }

    public function wrong(): Response
    {
        return $this->view->display(['passed' => 1]);
    }

    /**
     * @return array<string, int>
     */
    private function more(): array
    {
        return ['b' => 2];
    }
}
