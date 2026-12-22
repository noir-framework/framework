<?php

declare(strict_types=1);

namespace Noirapi\Lib\Db\MariaDb;

/**
 * Small rules about MariaDB values that the function classes share.
 *
 * @psalm-api
 */
final class Values
{
    /** sign, whole part, fraction */
    private const string NUMBER = '/^\s*([-+]?)(\d*)(?:\.(\d*))?/';

    /** three times the microseconds in 9999 years */
    private const int LIMIT = 1_000_000_000_000_000_000;

    private const int MAX_TIME_MICROS = (838 * 3600 + 59 * 60 + 59) * Temporal::MICROS_PER_SECOND;

    /**
     * A value as the text MariaDB's string functions see: numbers in their shortest form (0.1, not
     * 0.10000000000000001), NULL stays null.
     *
     * @psalm-pure
     */
    public static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_string($value) => $value,
            is_float($value) => Decimal::text($value) ?? (string) $value,
            is_scalar($value) => (string) $value,
            default => null,
        };
    }

    /**
     * A DATE or DATETIME (a TIME is not a date).
     *
     * @psalm-pure
     */
    public static function date(mixed $value): ?Temporal
    {
        $date = Temporal::parse($value);

        return $date === null || $date->kind === Temporal::TIME ? null : $date;
    }

    /**
     * A signed duration as MariaDB's TIME, clipped to ±838:59:59.
     *
     * @psalm-pure
     */
    public static function duration(int $micros, int $decimals): string
    {
        $micros = max(-self::MAX_TIME_MICROS, min(self::MAX_TIME_MICROS, $micros));

        return new Temporal(Temporal::TIME, 0, 0, 0, $micros, $decimals)->format();
    }

    /**
     * A number's fractional digits, at most 6 (1.5 has one); a text with a fraction has all 6, as in MariaDB. MariaDB
     * gives a text without one 6 too ('2' is 2.000000): not here, as SQLite would store and compare those zeros.
     *
     * @psalm-pure
     */
    public static function decimalsOf(mixed $number): int
    {
        if (! is_scalar($number)) {
            return 0;
        }
        $match = [];
        preg_match(self::NUMBER, (string) $number, $match);
        $digits = self::decimals(rtrim($match[3] ?? '', '0'));

        return $digits > 0 && is_string($number) ? 6 : $digits;
    }

    /**
     * Seconds as microseconds, by a text's leading number; further digits are cut off, not rounded.
     *
     * @psalm-pure
     */
    public static function secondMicros(int|float|string|bool $seconds): int
    {
        $match = [];
        preg_match(self::NUMBER, (string) self::text($seconds), $match);
        $micros = self::scaled((int) ($match[2] ?? 0), Temporal::MICROS_PER_SECOND) + self::fractionMicros($match[3] ?? '');

        return ($match[1] ?? '') === '-' ? -$micros : $micros;
    }

    /**
     * $number × $scale, held within ±LIMIT: any more is out of MariaDB's range too, and would overflow an integer.
     *
     * @psalm-pure
     */
    public static function scaled(int|float $number, int $scale): int
    {
        $most = intdiv(self::LIMIT, $scale);

        return (int) max(-$most, min($most, $number)) * $scale;
    }

    /**
     * How many fractional digits a fraction's text has, at most 6.
     *
     * @psalm-pure
     */
    public static function decimals(string $digits): int
    {
        return min(6, strlen($digits));
    }

    /**
     * '5' → 500000, '123456' → 123456: a fraction's digits as microseconds.
     *
     * @psalm-pure
     */
    public static function fractionMicros(string $digits): int
    {
        return $digits === '' ? 0 : (int) str_pad(substr($digits, 0, 6), 6, '0');
    }

    /**
     * @psalm-pure
     */
    public static function isValidDate(int $year, int $month, int $day): bool
    {
        return $year >= 0 && $year <= 9999 && $month >= 1 && $month <= 12 && $day >= 1
            && $day <= Calendar::daysInMonth($year, $month);
    }
}
