<?php

declare(strict_types=1);

namespace Noirapi\Tests\Schema;

use Nette\Schema\Expect;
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

    /**
     * A bot does not send the field at all.
     */
    public function testAMissingFieldIsRefused(): void
    {
        $process = static fn (Recaptcha $captcha): mixed
            => new Processor()->process(Expect::structure(['captcha' => $captcha])->castTo('array'), []);

        self::assertSame(['captcha' => null], $process(self::answering(false)->secret('key')->nullable()));
        self::assertSame(['captcha' => null], $process(self::answering(false)->secret('key')->required(false)));
        $this->expectException(ValidationException::class);
        $process(self::answering(false)->secret('key'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function answers(): iterable
    {
        yield 'a person here' => ['{"success": true, "hostname": "Example.com", "action": "login", "score": 0.9}', true];
        yield 'a bot' => ['{"success": true, "hostname": "example.com", "action": "login", "score": 0.1}', false];
        yield 'another action' => ['{"success": true, "hostname": "example.com", "action": "view", "score": 0.9}', false];
        yield 'another site' => ['{"success": true, "hostname": "evil.example", "action": "login", "score": 0.9}', false];
        yield 'v2 has no score' => ['{"success": true, "hostname": "example.com"}', false];
    }

    #[DataProvider('answers')]
    public function testHostnameActionAndScore(string $answer, bool $accepted): void
    {
        $schema = self::answering($answer)->secret('key')->ip('192.0.2.1')->hostname('example.com')->score(0.5, 'login');
        if (! $accepted) {
            $this->expectException(ValidationException::class);
        }

        self::assertTrue(new Processor()->process($schema, 'token'));
    }

    public function testAnArrayIsRefused(): void
    {
        $this->expectException(ValidationException::class);
        new Processor()->process(self::answering('{"success": true}')->secret('key'), ['token']);
    }
}
