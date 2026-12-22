<?php

declare(strict_types=1);

namespace Noirapi\Tests\Http;

use Noirapi\Config;
use Noirapi\Lib\Http\TrustedHosts;
use Noirapi\Lib\Http\TrustedProxies;
use Noirapi\Lib\Request;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;

final class TrustedHostsTest extends TestCase
{
    #[After]
    public function reset(): void
    {
        Config::set('public_url', null);
    }

    public function testAllows(): void
    {
        $hosts = new TrustedHosts(['Example.com', '*.example.org', '[::1]']);

        foreach (['example.com', 'EXAMPLE.com:8443', 'a.example.org', 'a.b.example.org:80', '[::1]:8000', '[::1]'] as $host) {
            self::assertTrue($hosts->allows($host), $host);
        }
        foreach (['', 'evil.test', 'www.example.com', 'example.com.evil.test', 'example.org', 'evilexample.org', 'example.com@evil.test'] as $host) {
            self::assertFalse($hosts->allows($host), $host);
        }
        self::assertTrue(new TrustedHosts()->allows('anything'));
    }

    public function testValidEntries(): void
    {
        foreach (['example.com', '*.example.com', 'localhost', '192.0.2.1', '[2001:db8::1]'] as $entry) {
            self::assertTrue(TrustedHosts::valid($entry), $entry);
        }
        foreach (['https://example.com', 'example.com:80', 'example.com/x', '*', '', 5] as $entry) {
            self::assertFalse(TrustedHosts::valid($entry), (string) $entry);
        }
    }

    public function testPublicUrl(): void
    {
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '192.0.2.1', 'HTTP_HOST' => 'evil.test'];
        $request = Request::fromGlobals($server, [], [], [], [], new TrustedProxies());
        self::assertSame('http://evil.test', $request->publicUrl());

        Config::set('public_url', 'https://app.example.com/');
        self::assertSame('https://app.example.com', $request->publicUrl());
    }
}
