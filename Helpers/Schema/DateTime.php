<?php

/**
 * @noinspection PhpUnused
 * @noinspection UnusedFunctionResultInspection
 * @noinspection ContractViolationInspection
 */

declare(strict_types=1);

namespace Noirapi\Helpers\Schema;

use DateTimeZone;
use Exception;
use InvalidArgumentException;
use Nette\Schema\Context;
use Nette\Schema\Message;
use Nette\Schema\Schema;
use Override;

use function gettype;
use function is_string;

/** @psalm-api  */
class DateTime implements Schema
{
    protected bool $required = false;
    protected string $name;
    protected bool $nullable = false;
    protected string $format;
    protected ?DateTimeZone $timeZone;
    /** @psalm-suppress PropertyNotSetInConstructor  */
    protected string $output_format;

    protected \DateTime|null $date = null;
    protected \DateTime|null $time = null;
    protected ?string $default = null;

    /**
     * @param string $format
     * @param DateTimeZone|null $timeZone
     * @param string $name
     * @throws Exception
     */
    public function __construct(string $format = 'Y-m-d H:i:s', ?DateTimeZone $timeZone = null, string $name = 'DateTime') //phpcs:ignore
    {
        $this->format = $format;
        $this->timeZone = $timeZone ?? new DateTimeZone(date_default_timezone_get());
        $this->name = $name;
    }

    /**
     * @throws InvalidArgumentException when $time does not match $format
     */
    public function setTime(string $time, string $format): self
    {
        $this->time = $this->fixedPart($time, $format);

        return $this;
    }

    /**
     * @param string $date
     * @param string $format
     *
     * @return $this
     *
     * @throws InvalidArgumentException when $date does not match $format
     */
    public function setDate(string $date, string $format): self
    {
        $this->date = $this->fixedPart($date, $format);

        return $this;
    }

    /**
     * @param string $value date string in the schema's own format
     *
     * @return $this
     *
     * @psalm-external-mutation-free
     */
    public function default(string $value): self
    {
        $this->default = $value;

        return $this;
    }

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
     * @param string $format
     *
     * @return $this
     *
     * @psalm-external-mutation-free
     */
    public function format(string $format): self
    {
        $this->output_format = $format;

        return $this;
    }

    /**
     * @param mixed $value
     * @param Context $context
     * @return string|\DateTime|null
     * @psalm-suppress MissingParamType
     */
    #[Override]
    public function normalize(mixed $value, Context $context): string|null|\DateTime
    {

        if ($this->rejectEmptyValue($value, $context)) {
            return null;
        }

        $normalized = null;

        if ($value !== '') {
            $normalized = is_string($value) ? $this->parse($value, $this->format) : false;
        }

        // the fixed part goes with a valid value, it does not stand in for a wrong one
        if ($normalized !== false) {
            $normalized = $this->applyFixedTime($this->applyFixedDate($normalized));
        }

        if (empty($normalized)) {
            $context->addError("The option %path% expects $this->name to match pattern '$this->format', '" . self::shown($value) . "' given.", Message::PatternMismatch); //phpcs:ignore

            return null;
        }

        if (! empty($this->output_format)) {
            return $normalized->format($this->output_format);
        }

        return $normalized;
    }

    /**
     * $value as a date in $format, false when it is not one.
     *
     * @psalm-impure
     */
    private function parse(string $value, string $format): \DateTime|false
    {
        if (str_contains($value, "\0")) { // which would throw
            return false;
        }

        $date = \DateTime::createFromFormat($format, $value, $this->timeZone);
        // createFromFormat() rolls impossible dates over (2024-02-31 -> 2024-03-02): reject them.
        $errors = \DateTime::getLastErrors();

        return $errors !== false && $errors['warning_count'] > 0 ? false : $date;
    }

    /**
     * @throws InvalidArgumentException when $value does not match $format
     *
     * @psalm-impure
     */
    private function fixedPart(string $value, string $format): \DateTime
    {
        $date = $this->parse($value, $format);

        return $date !== false ? $date : throw new InvalidArgumentException("'$value' does not match the format '$format'");
    }

    /**
     * A value for an error message: a form can send an array too.
     *
     * @psalm-pure
     */
    private static function shown(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : get_debug_type($value);
    }

    /**
     * Checks the early-exit conditions for an empty/missing $value, adding a
     * Context error for the invalid cases. Returns true if normalize() should
     * return null without going any further.
     *
     * @param mixed $value
     * @param Context $context
     * @return bool
     */
    private function rejectEmptyValue(mixed $value, Context $context): bool
    {
        if ($this->nullable && empty($value)) {
            return true;
        }

        if (! is_string($value) && empty($value)) {
            $type = gettype($value);
            $context->addError("The option %path% expects $this->name($this->format), $type(" . self::shown($value) . ") given.", Message::PatternMismatch); //phpcs:ignore

            return true;
        }

        if (! $this->nullable && $value === '') {
            $context->addError("The option %path% expects not-nullable $this->name, nothing given.", Message::PatternMismatch); //phpcs:ignore

            return true;
        }

        return false;
    }

    /**
     * Overlays $this->date onto $normalized if a fixed date was configured
     * via date(), or falls back to it entirely if $normalized is empty.
     *
     * @param \DateTime|null $normalized
     * @return \DateTime|null
     */
    private function applyFixedDate(\DateTime|null $normalized): \DateTime|null
    {
        if (empty($this->date)) {
            return $normalized;
        }

        if (! empty($normalized)) {
            $normalized->setDate((int)$this->date->format('Y'), (int)$this->date->format('m'), (int)$this->date->format('d')); //phpcs:ignore

            return $normalized;
        }

        return $this->date;
    }

    /**
     * Overlays $this->time onto $normalized if a fixed time was configured
     * via time(), or falls back to it entirely if $normalized is empty.
     *
     * @param \DateTime|null $normalized
     * @return \DateTime|null
     */
    private function applyFixedTime(\DateTime|null $normalized): \DateTime|null
    {
        if (! isset($this->time)) {
            return $normalized;
        }

        if (! empty($normalized)) {
            $normalized->setTime((int)$this->time->format('H'), (int)$this->time->format('i'), (int)$this->time->format('s')); //phpcs:ignore

            return $normalized;
        }

        return $this->time;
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
     * @noinspection ReturnTypeCanBeDeclaredInspection
     * @noinspection PhpMissingReturnTypeInspection
     */
    #[Override]
    public function completeDefault(Context $context)
    {
        if ($this->required) {
            $context->addError('The mandatory option %path% is missing.', Message::MissingItem);

            return null;
        }

        if ($this->default !== null) {
            return $this->normalize($this->default, $context);
        }

        return null;
    }
}
