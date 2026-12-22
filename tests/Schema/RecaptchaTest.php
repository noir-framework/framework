<?php

declare(strict_types=1);

namespace Noirapi\Tests\Schema;

use Nette\Schema\Processor;
use Nette\Schema\ValidationException;
use Noirapi\Helpers\Schema\Recaptcha;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecaptchaTest extends TestCase
{
    private static function answering(string|false $answer): Recaptcha
    {
        return new class ($answer) extends Recaptcha {
            public function __construct(private readonly string|false $answer)
            {
            }

            protected function ask(array $post): string|false
            {
                TestCase::assertSame(['secret' => 'key', 'response' => 'token', 'remoteip' => '192.0.2.1'], $post);

                return $this->answer;
            }
        };
    }

    public function testAcceptsWhatGoogleAccepts(): void
    {
        $schema = self::answering('{"success": true, "hostname": "example.com"}')->secret('key')->ip('192.0.2.1');

        self::assertTrue(new Processor()->process($schema, 'token'));
    }

    /**
     * @return iterable<string, array{string|false}>
     */
    public static function refusals(): iterable
    {
        yield 'refused token' => ['{"success": false, "error-codes": ["invalid-input-response"]}'];
        yield 'no success' => ['{}'];
        yield 'not a boolean' => ['{"success": "false"}'];
        yield 'not an object' => ['true'];
        yield 'not JSON' => ['<html>'];
        yield 'no answer' => [false];
    }

    #[DataProvider('refusals')]
    public function testRefusesEverythingElse(string|false $answer): void
    {
        $this->expectException(ValidationException::class);
        new Processor()->process(self::answering($answer)->secret('key')->ip('192.0.2.1'), 'token');
    }

    public function testAnArrayIsRefused(): void
    {
        $this->expectException(ValidationException::class);
        new Processor()->process(self::answering('{"success": true}')->secret('key'), ['token']);
    }
}
