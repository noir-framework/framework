<?php

/**
 * @noinspection PhpMissingReturnTypeInspection
 * @noinspection PhpUnused
 * @noinspection UnknownInspectionInspection
 * @noinspection ReturnTypeCanBeDeclaredInspection
 * @noinspection ContractViolationInspection
 */

declare(strict_types=1);

namespace Noirapi\Helpers\Schema;

use Nette\Schema\Context;
use Nette\Schema\Message;
use Nette\Schema\Schema;
use Override;

/**
 * @psalm-api
 * @SuppressWarnings("PHPMD.ShortClassName") matches its Schema-type siblings
 * (Port, Numeric, Domain, Cidr) - short, direct names are the convention here.
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one public fluent setter per
 * validation option is the intended API shape of this Schema implementation.
 */
class Ip implements Schema
{
    private bool $required = false;
    private bool $nullable = false;
    private string $from = 'string';
    private string $target = 'string';

    /**
     * @psalm-external-mutation-free
     */
    public function fromBin(): self
    {
        $this->from = 'bin';

        return $this;
    }

    /**
     * @return self
     *
     * @psalm-external-mutation-free
     */
    public function fromString(): self
    {
        $this->from = 'string';

        return $this;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function fromLong(): self
    {
        $this->from = 'long';

        return $this;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function toBin(): self
    {
        $this->target = 'bin';

        return $this;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function toString(): self
    {
        $this->target = 'string';

        return $this;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function toLong(): self
    {
        $this->target = 'long';

        return $this;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function required(bool $state = true): self
    {
        $this->required = $state;

        return $this;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function nullable(bool $state = true): self
    {
        $this->nullable = $state;

        return $this;
    }

    /**
     * @param mixed $value
     * @param Context $context
     * @return int|string|null
     */
    #[Override]
    public function normalize(mixed $value, Context $context)
    {

        // '0' is a valid long ip address
        /** @noinspection TypeUnsafeComparisonInspection */
        if ($this->nullable && (empty($value) && $value != '0')) {
            return null;
        }

        /** @noinspection TypeUnsafeComparisonInspection */
        if ($this->required && (empty($value) && $value != '0')) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError('The mandatory option %path% is empty.', Message::MissingItem);

            return null;
        }

        $from = $this->resolveFrom($value, $context);
        if ($from === null) {
            return null;
        }

        if (! filter_var($from, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6)) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError("The option %path% expects valid ip (ipv4|ipv6) address. ('$from') given", Message::TypeMismatch); //phpcs:ignore

            return null;
        }

        return $this->resolveTo($from, $context);
    }

    /**
     * Normalizes $value from $this->from's format into a plain ip-address
     * string, adding a Context error and returning null on any failure.
     *
     * @param mixed $value
     * @param Context $context
     * @return string|null
     */
    private function resolveFrom(mixed $value, Context $context): ?string
    {
        $from = match ($this->from) {
            'string' => is_string($value) ? $value : null,
            'long' => $this->resolveFromLong($value, $context),
            'bin' => $this->resolveFromBin($value, $context),
            default => null,
        };

        if (empty($from)) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError("The option %path% expects valid ip address. ('$from') given", Message::TypeMismatch);

            return null;
        }

        return $from;
    }

    /**
     * @param mixed $value
     * @param Context $context
     * @return string|null
     */
    private function resolveFromLong(mixed $value, Context $context): ?string
    {
        $value = is_int($value) ? (string) $value : $value;
        if (! is_string($value) || ! ctype_digit($value)) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError('The option %path% is not valid integer.', Message::TypeMismatch);

            return null;
        }

        $value = (int) $value;
        $from = long2ip($value);
        if ($value !== ip2long($from)) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError('The option %path% is not valid (long) ipv4 address.', Message::TypeMismatch);

            return null;
        }

        return $from;
    }

    /**
     * @param mixed $value
     * @param Context $context
     * @return string|null
     */
    private function resolveFromBin(mixed $value, Context $context): ?string
    {
        $from = is_string($value) ? inet_ntop($value) : false;
        if ($from === false || $value !== inet_pton($from)) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError('The option %path% is not valid (binary) ip address.', Message::TypeMismatch);

            return null;
        }

        return $from;
    }

    /**
     * Converts the normalized $from ip-address string into the
     * $this->target format, adding a Context error and returning null on any failure.
     *
     * @param string $from
     * @param Context $context
     * @return int|string|null
     */
    private function resolveTo(string $from, Context $context)
    {
        switch ($this->target) {
            case 'string':
                $converted = $from;

                break;

            case 'long':
                if (str_contains($from, ':')) {
                    /** @noinspection UnusedFunctionResultInspection */
                    $context->addError('The option %path% unable to convert ipv6 address to long', Message::TypeMismatch); //phpcs:ignore

                    return null;
                }
                $converted = ip2long($from);

                break;

            case 'bin':
                $converted = inet_pton($from);

                break;
        }

        /**
         * @noinspection PhpUndefinedVariableInspection
         * @phpstan-ignore-next-line
         */
        if (empty($converted) && $converted !== 0) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError('The option %path% unable to produce valid ip address', Message::TypeMismatch);

            return null;
        }

        return $converted;
    }

    /**
     * @param mixed $value
     * @param mixed $base
     *
     * @return mixed
     *
     * @psalm-pure
     */
    #[Override]
    public function merge(mixed $value, mixed $base): mixed
    {
        return $value;
    }

    /**
     * @param mixed $value
     * @param Context $context
     *
     * @return mixed
     *
     * @psalm-pure
     */
    #[Override]
    public function complete(mixed $value, Context $context): mixed
    {
        return $value;
    }

    /** @noinspection ReturnTypeCanBeDeclaredInspection */
    #[Override]
    public function completeDefault(Context $context)
    {
        if ($this->required) {
            /** @noinspection UnusedFunctionResultInspection */
            $context->addError('The mandatory option %path% is missing.', Message::MissingItem);
        }

        return null;
    }
}
