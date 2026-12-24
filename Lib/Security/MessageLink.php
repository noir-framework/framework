<?php

declare(strict_types=1);

namespace Noirapi\Lib\Security;

use InvalidArgumentException;
use Noirapi\Config;
use Noirapi\Exceptions\ConfigException;
use Noirapi\Helpers\Message;
use Noirapi\Helpers\MessageType;

use function is_string;

/**
 * Flash messages in a link, for a redirect to another domain, where the session is not shared (docs/controller.md).
 * Whoever sends a visitor a link picks its text too, so only links made by url() show one: they carry a signature with
 * the `app_secret_key`, for one host and TTL seconds. Config `url_messages: any` shows the message of every link.
 *
 * @psalm-api
 */
final class MessageLink
{
    /** config url_messages: show only signed messages (the default) */
    public const string SIGNED = 'signed';
    public const string ANY = 'any';
    private const int TTL = 300;
    private const string PURPOSE = 'message-link';

    /**
     * $url (absolute, of an app with the same app_secret_key) with the message to show there.
     *
     * @throws ConfigException without a usable app_secret_key
     */
    public static function url(string $url, string $text, MessageType $type = MessageType::Info): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host)) {
            throw new InvalidArgumentException('A message link needs an absolute URL; on the same site use message()');
        }
        $expires = (string) (time() + self::TTL);
        $query = http_build_query([
            'message'         => $text,
            'type'            => $type->value,
            'message_expires' => $expires,
            'message_sign'    => Signer::fromConfig()->sign(self::PURPOSE, self::signed($host, $expires, $type->value, $text)),
        ]);
        [$address, $fragment] = [...explode('#', $url, 2), null];

        return $address . (str_contains($address, '?') ? '&' : '?') . $query . ($fragment === null ? '' : '#' . $fragment);
    }

    /**
     * The message a request to $host (a port in it does not matter) brings in its query $get, or null: none, or not one to show.
     *
     * @param array<array-key, mixed> $get
     */
    public static function read(array $get, string $host): ?Message
    {
        $text = $get['message'] ?? null;
        $type = $get['type'] ?? null;
        if (! is_string($text) || ! is_string($type)) {
            return null;
        }
        if (Config::get('url_messages') !== self::ANY && ! self::isSigned($get, $host, $type, $text)) {
            return null;
        }
        $text = strip_tags($text);

        return $text === '' ? null : Message::new($text, $type);
    }

    /**
     * @param array<array-key, mixed> $get
     */
    private static function isSigned(array $get, string $host, string $type, string $text): bool
    {
        $expires = $get['message_expires'] ?? null;
        $signature = $get['message_sign'] ?? null;
        if (! is_string($expires) || ! is_string($signature) || (int) $expires < time()) {
            return false;
        }

        $host = (string) parse_url('//' . $host, PHP_URL_HOST);

        try {
            return Signer::fromConfig()->verify(self::PURPOSE, self::signed($host, $expires, $type, $text), $signature);
        } catch (ConfigException) {
            return false; // no app_secret_key, so no link of ours; and no error page for whoever makes one up
        }
    }

    /**
     * @psalm-pure
     */
    private static function signed(string $host, string $expires, string $type, string $text): string
    {
        // the text goes last: it is the only part that may contain a line end
        return implode("\n", [strtolower($host), $expires, $type, $text]);
    }
}
