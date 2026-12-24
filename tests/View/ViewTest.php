<?php

declare(strict_types=1);

namespace Noirapi\Tests\View;

use Noirapi\Config;
use Noirapi\Exceptions\FileNotFoundException;
use Noirapi\Helpers\Message;
use Noirapi\Lib\Http\TrustedProxies;
use Noirapi\Lib\Request;
use Noirapi\Lib\Response;
use Noirapi\Lib\Security\SecurityHeaders;
use Noirapi\Lib\View;
use Noirapi\Lib\View\FilterExtension;
use Noirapi\Tests\Support\TempApp;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;

final class ViewTest extends TestCase
{
    private TempApp $app;

    #[Before]
    public function createApp(): void
    {
        $_SESSION = [];
        $this->app = new TempApp([
            'app/views/items/show.latte' => '<p>{$name}</p>',
            'app/views/items/script.latte' => '<script {nonce}>go()</script>',
            'app/views/items/flash.latte' => '{if $message}{$message->message}{/if}',
            'app/views/items/alert.latte' => '<p {nonce}>page</p>{message}',
            'app/views/userProfile/index.latte' => 'profile',
            'app/layouts/titled.latte' => '<title>{title}</title>',
            'app/layouts/main.latte' => '<main>{include $template}</main>',
        ]);
    }

    #[After]
    public function removeApp(): void
    {
        $this->app->remove();
        $_SESSION = [];
        Config::set('security_headers', null);
        SecurityHeaders::reset();
    }

    private static function view(string $function, bool $ajax = false): View
    {
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/items', 'REMOTE_ADDR' => '10.0.0.1'];
        if ($ajax) {
            $server['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        }

        $request = Request::fromGlobals($server, [], [], [], [], new TrustedProxies());
        $request->controller = 'Items';
        $request->function = $function;

        return new View($request, new Response());
    }

    public function testDisplaysTheActionTemplateEscaped(): void
    {
        $response = self::view('show')->display(['name' => '<b>Ann</b>']);

        self::assertSame('<p>&lt;b&gt;Ann&lt;/b&gt;</p>', $response->getBody());
    }

    public function testLayoutWrapsTheTemplate(): void
    {
        $view = self::view('show');
        $view->setLayout('main');

        self::assertSame('<main><p>x</p></main>', $view->display(['name' => 'x'])->getBody());
    }

    public function testAjaxSkipsTheLayout(): void
    {
        $view = self::view('show', ajax: true);
        $view->setLayout('main');

        self::assertSame('<p>x</p>', $view->display(['name' => 'x'])->getBody());
    }

    /**
     * With and without the layout under one address: a cache in between must keep them apart.
     */
    public function testCachesKeepBothFormsApart(): void
    {
        $view = self::view('show', ajax: true);
        $view->setLayout('main');
        self::assertSame('X-Requested-With, Sec-Fetch-Mode', $view->display(['name' => 'x'])->getHeaders()['Vary'] ?? null);

        self::assertArrayNotHasKey('Vary', self::view('show')->display(['name' => 'x'])->getHeaders());
    }

    public function testPrettyJsonIsSafeInAPage(): void
    {
        $json = FilterExtension::json_prettify(['a' => "</script><b title='x'>&"]);

        self::assertDoesNotMatchRegularExpression("/[<>&']/", $json);
        self::assertSame(['a' => "</script><b title='x'>&"], json_decode($json, true));
    }

    public function testFlashMessageIsShownOnce(): void
    {
        $_SESSION['message'] = Message::new('Saved');

        self::assertSame('Saved', self::view('flash')->display()->getBody());
        self::assertArrayNotHasKey('message', $_SESSION);
    }

    public function testCspNonceReachesTheView(): void
    {
        self::assertSame('<script >go()</script>', self::view('script')->display()->getBody());

        Config::set('security_headers', ['csp' => 'default']);
        $body = self::view('script')->display()->getBody();

        self::assertSame('<script nonce="' . SecurityHeaders::nonce() . '">go()</script>', $body);
    }

    public function testFlashMessageGetsThePageNonce(): void
    {
        Config::set('security_headers', ['csp' => 'default']);
        $_SESSION['message'] = Message::new('Saved');

        $body = self::view('alert')->display()->getBody();
        $nonce = 'nonce="' . htmlspecialchars(SecurityHeaders::nonce(), ENT_QUOTES) . '"';

        self::assertStringStartsWith('<p ' . $nonce . '>page</p>', $body);
        self::assertStringContainsString('Saved', $body);
        self::assertStringContainsString('<script ' . $nonce . '>', $body);
        self::assertSame(2, substr_count($body, 'nonce="'), 'every nonce in the page is the page\'s nonce');
    }

    public function testFlashMessageWithoutCspHasNoNonce(): void
    {
        $_SESSION['message'] = Message::new('Saved');

        $body = self::view('alert')->display()->getBody();

        self::assertStringContainsString('Saved', $body);
        self::assertStringNotContainsString('nonce', $body);
    }

    public function testMissingTemplatesAndLayouts(): void
    {
        self::assertTrue(self::view('show')->templateExists('show'));
        self::assertFalse(self::view('show')->templateExists('nope'));
        self::assertTrue(self::view('show')->layoutExists('main'));

        $this->expectException(FileNotFoundException::class);
        self::view('show')->setLayout('nope');
    }

    public function testPrint(): void
    {
        self::assertSame('<main><p>y</p></main>', self::view('show')->print('main', 'show', ['name' => 'y']));
    }

    public function testTitleIsEscaped(): void
    {
        $view = self::view('show')->setLayout('titled');
        $view->layout->setTitle('</title><script>alert(1)</script> A &ndash; "B" & C');

        self::assertSame(
            '<title>&lt;/title&gt;&lt;script&gt;alert(1)&lt;/script&gt; A &ndash; &quot;B&quot; &amp; C</title>',
            $view->display(['name' => 'x'])->getBody(),
        );
    }

    public function testTemplateExistsInACamelCaseFolder(): void
    {
        $view = self::view('show');

        self::assertTrue($view->templateExists('index', 'UserProfile'));
        self::assertStringEndsWith('/userProfile/index.latte', (string) $view->setTemplate('index', 'UserProfile')->getTemplate());
    }

    public function testAddUrlVarEncodes(): void
    {
        self::view('show');
        self::assertSame('?q=a%26b%3Dc%23d', View::addUrlVar('q', 'a&b=c#d'));
        self::assertSame('?page=2', View::addUrlVar('page', 2));
    }

    public function testDateFormatOfAWrongDateIsEmpty(): void
    {
        self::assertSame('24 Dec 2026', FilterExtension::date_format('2026-12-24 10:00:00', 'd M Y'));
        self::assertSame('', FilterExtension::date_format('', 'd M Y'));
        self::assertSame('', FilterExtension::date_format('not a date', 'd M Y'));
    }
}
