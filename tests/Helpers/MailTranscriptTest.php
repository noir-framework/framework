<?php

declare(strict_types=1);

namespace Noirapi\Tests\Helpers;

use Noirapi\Helpers\Mail;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class MailTranscriptTest extends TestCase
{
    /**
     * getDebug() ends in logs and tickets; the login in it is only base64.
     */
    public function testTheLoginIsLeftOut(): void
    {
        $shown = (string) new ReflectionMethod(Mail::class, 'withoutLogin')->invoke(null, implode("\n", [
            '[2026-01-01T00:00:00.000000+00:00] < 220 mail.example.com',
            '[2026-01-01T00:00:00.000000+00:00] > AUTH LOGIN',
            '[2026-01-01T00:00:00.000000+00:00] < 334 VXNlcm5hbWU6',
            '[2026-01-01T00:00:00.000000+00:00] > dXNlcg==',
            '[2026-01-01T00:00:00.000000+00:00] < 334 UGFzc3dvcmQ6',
            '[2026-01-01T00:00:00.000000+00:00] > c2VjcmV0',
            '[2026-01-01T00:00:00.000000+00:00] < 535 no',
            '[2026-01-01T00:00:00.000000+00:00] > AUTH PLAIN AHVzZXIAc2VjcmV0',
            '[2026-01-01T00:00:00.000000+00:00] < 235 ok',
            '[2026-01-01T00:00:00.000000+00:00] > MAIL FROM:<a@example.com>',
            '',
        ]));

        foreach (['dXNlcg==', 'c2VjcmV0', 'AHVzZXIAc2VjcmV0'] as $secret) {
            self::assertStringNotContainsString($secret, $shown);
        }
        self::assertStringContainsString('> AUTH PLAIN ***', $shown);
        self::assertStringContainsString('> MAIL FROM:<a@example.com>', $shown);
        self::assertStringContainsString('< 235 ok', $shown);
    }
}
