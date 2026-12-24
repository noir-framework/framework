<?php

/**
 * @noinspection ContractViolationInspection
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace Noirapi\Helpers\Schema;

use JsonException;
use Nette\Schema\Context;
use Nette\Schema\Message;
use Nette\Schema\Schema;
use Override;

/**
 * @psalm-api
 * @psalm-suppress MissingConstructor
 */
class Recaptcha implements Schema
{
    /** null: required, unless nullable() */
    private ?bool $required = null;
    private bool $nullable = false;

    private string $secret;
    private string $address;

    /** @var list<string> */
    private array $hostnames = [];
    private ?string $action = null;
    private ?float $minScore = null;

    /**
     * @param bool $state
     *
     * @return $this
     *
     * @psalm-external-mutation-free
     */
    public function required(bool $state = true): self
    {

        $this->required = $state;

        return $this;
    }

    /**
     * @param bool $state
     *
     * @return $this
     *
     * @psalm-external-mutation-free
     */
    public function nullable(bool $state = true): self
    {

        $this->nullable = $state;

        return $this;
    }

    /**
     * @param string $secret
     *
     * @return $this
     *
     * @psalm-external-mutation-free
     */
    public function secret(string $secret): self
    {

        $this->secret = $secret;

        return $this;
    }

    /**
     * @psalm-external-mutation-free
     *
     * @SuppressWarnings("PHPMD.ShortMethodName") public API the apps call as ->ip($remoteAddr).
     */
    public function ip(string $address): self
    {

        $this->address = $address;

        return $this;
    }

    /**
     * The hosts the captcha may have been solved on. Without it, a token of any site with the same key passes.
     *
     * @psalm-external-mutation-free
     */
    public function hostname(string ...$hostnames): self
    {
        $this->hostnames = array_values(array_map(strtolower(...), $hostnames));

        return $this;
    }

    /**
     * reCAPTCHA v3: the page's action, and the lowest score (0.0 a bot, 1.0 a person) to accept. v3 answers "success"
     * to bots too, with a low score.
     *
     * @psalm-external-mutation-free
     */
    public function score(float $min, ?string $action = null): self
    {
        $this->minScore = $min;
        $this->action = $action;

        return $this;
    }

    /**
     * @param $value
     * @param Context $context
     * @return bool|null
     * @psalm-suppress MissingParamType
     */
    #[Override]
    public function normalize($value, Context $context): ?bool
    {

        if ($this->nullable && empty($value)) {
            return null;
        }

        if (! $this->nullable && empty($value)) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError('The option %path% requires valid recaptcha response', Message::PatternMismatch);

            return false;
        }

        if (empty($this->secret)) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError('The option %path% requires valid recaptcha secret', Message::PatternMismatch);

            return false;
        }

        if (! is_string($value) || ! $this->verify($value, $this->secret)) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError('Captcha verification failed', Message::PatternMismatch);

            return false;
        }

        return true;
    }

    /**
     * @param $value
     * @param $base
     *
     * @return mixed
     *
     * @psalm-suppress MissingParamType
     *
     * @psalm-pure
     */
    #[Override]
    public function merge($value, $base): mixed
    {

        return $value;
    }

    /**
     * @param $value
     * @param Context $context
     *
     * @return mixed
     *
     * @psalm-suppress MissingParamType
     *
     * @psalm-pure
     */
    #[Override]
    public function complete($value, Context $context): mixed
    {

        return $value;
    }

    /**
     * @param Context $context
     * @return null
     */
    #[Override]
    public function completeDefault(Context $context): null
    {

        // a bot leaves the field out: that must not pass for a solved captcha
        if ($this->required ?? ! $this->nullable) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError('The mandatory option %path% is missing.', Message::MissingItem);
        }

        return null;
    }

    /**
     * @param string $code
     * @param string $secret
     * @return bool
     */
    private function verify(string $code, string $secret): bool
    {

        $post = [
            'secret'   => $secret,
            'response' => $code,
        ];

        if (! empty($this->address)) {
            $post['remoteip'] = $this->address;
        }

        $result = $this->ask($post);
        if ($result === false) {
            return false;
        }

        try {
            $res = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        // the answer to a refused token has "success" too: it is false there
        return is_array($res) && ($res['success'] ?? null) === true && $this->fits($res);
    }

    /**
     * @param array<array-key, mixed> $answer
     *
     * @psalm-mutation-free
     */
    private function fits(array $answer): bool
    {
        $host = $answer['hostname'] ?? null;
        $score = $answer['score'] ?? null;

        return ($this->hostnames === [] || (is_string($host) && in_array(strtolower($host), $this->hostnames, true)))
            && ($this->action === null || ($answer['action'] ?? null) === $this->action)
            && ($this->minScore === null || ((is_float($score) || is_int($score)) && $score >= $this->minScore));
    }

    /**
     * Google's answer to a verification request, false when there is none.
     *
     * @param array<string, string> $post
     */
    protected function ask(array $post): string|false
    {
        $context = stream_context_create([
            'http' => [
                'method'  => 'POST',
                'header'  => 'Content-type: application/x-www-form-urlencoded',
                'content' => http_build_query($post),
                'timeout' => 10,
            ],
        ]);

        return file_get_contents('https://www.google.com/recaptcha/api/siteverify', false, $context);
    }
}
