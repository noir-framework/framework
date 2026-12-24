<?php

declare(strict_types=1);

namespace Noirapi\Tests;

use InvalidArgumentException;
use Noirapi\Config;
use Noirapi\Helpers\MessageType;
use Noirapi\Lib\Security\MessageLink;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;

final class MessageLinkTest extends TestCase
{
    #[Before]
    public function configure(): void
    {
        Config::set('app_secret_key', str_repeat('k', 32));
        Config::set('url_messages', null);
    }

    #[After]
    public function reset(): void
    {
        Config::set('app_secret_key', null);
        Config::set('url_messages', null);
    }

    public function testASignedMessageShows(): void
    {
        $url = MessageLink::url('https://Shop.test:8443/a?b=1#c', "Saved <b>now</b>\nyes", MessageType::Success);
        self::assertStringStartsWith('https://Shop.test:8443/a?b=1&message=', $url);
        self::assertStringEndsWith('#c', $url);

        $message = MessageLink::read(self::query($url), 'shop.test:8443');
        self::assertSame("Saved now\nyes", $message?->message);
        self::assertSame(MessageType::Success, $message->type);
    }

    public function testAnythingElseDoesNot(): void
    {
        $get = self::query(MessageLink::url('https://shop.test/', 'Saved'));

        self::assertNull(MessageLink::read(['message' => 'Call us', 'type' => 'danger'], 'shop.test'));
        self::assertNull(MessageLink::read(['message' => 'Call us'] + $get, 'shop.test'));
        self::assertNull(MessageLink::read(['type' => 'danger'] + $get, 'shop.test'));
        self::assertNull(MessageLink::read(['message_expires' => (string) (time() + 9_999)] + $get, 'shop.test'));
        self::assertNull(MessageLink::read(['message_expires' => '1'] + $get, 'shop.test'));
        self::assertNull(MessageLink::read($get, 'other.test'));
        self::assertNull(MessageLink::read(['message' => ['x']] + $get, 'shop.test'));
        self::assertNotNull(MessageLink::read($get, 'shop.test'));
    }

    public function testWithoutAKeyNoneShows(): void
    {
        $get = self::query(MessageLink::url('https://shop.test/', 'Saved'));
        Config::set('app_secret_key', null);

        self::assertNull(MessageLink::read($get, 'shop.test'), 'and no exception');
    }

    public function testUnsignedOnesShowOnRequest(): void
    {
        Config::set('url_messages', MessageLink::ANY);
        Config::set('app_secret_key', null);

        self::assertSame('Hi', MessageLink::read(['message' => '<i>Hi</i>', 'type' => 'info'], 'shop.test')?->message);
        self::assertNull(MessageLink::read(['message' => '<i></i>', 'type' => 'info'], 'shop.test'));
        self::assertNull(MessageLink::read(['message' => 'Hi'], 'shop.test'));
    }

    public function testARelativeUrlIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MessageLink::url('/dashboard', 'Saved');
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function query(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }
}
