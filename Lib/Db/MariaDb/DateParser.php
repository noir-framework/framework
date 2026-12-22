<?php

declare(strict_types=1);

namespace Noirapi\Lib\Db\MariaDb;

/**
 * STR_TO_DATE(): reads text by MariaDB's `%` specifiers. A DATETIME when the format has date and time parts, a DATE
 * or TIME when only one; null when the text does not match. A text that ends early leaves the other parts zero, one
 * that goes on is cut off. MariaDB checks ranges only ('31/02/2026' gives '2026-02-31'), and parts the format lacks
 * are zero.
 *
 * @psalm-api
 */
final class DateParser extends TextReader
{
    /** specifier => [part, digits] */
    private const array NUMBERS = [
        'Y' => ['year', 4], 'y' => ['shortYear', 2], 'm' => ['month', 2], 'c' => ['month', 2], 'd' => ['day', 2],
        'e' => ['day', 2], 'H' => ['hour', 2], 'k' => ['hour', 2], 'h' => ['hour', 2], 'I' => ['hour', 2],
        'l' => ['hour', 2], 'i' => ['minute', 2], 'S' => ['second', 2], 's' => ['second', 2], 'j' => ['dayOfYear', 3],
    ];
    /** specifiers that make the answer a DATE, a TIME or (both) a DATETIME */
    private const string DATE_SPECIFIERS = '/%[YymcdeDjMbaW]/';
    private const string TIME_SPECIFIERS = '/%[HkhIliSsTrf]/';

    /** @var array<string, int> */
    private array $parts = ['year' => 0, 'month' => 0, 'day' => 0, 'dayOfYear' => 0, 'hour' => 0, 'minute' => 0, 'second' => 0];
    private int $micros = 0;
    private ?bool $afternoon = null;

    /**
     * @psalm-pure
     */
    public static function parse(string $text, string $format): ?string
    {
        $parser = new self($text);

        return $parser->sequence($format) ? $parser->result($format) : null;
    }

    /**
     * Reads the text from the current position by $format (also %T's and %r's own formats) until either ends. Spaces
     * may stand before anything.
     *
     * @psalm-external-mutation-free
     */
    private function sequence(string $format): bool
    {
        $length = strlen($format);
        for ($i = 0; $i < $length; $i++) {
            if (ctype_space($format[$i])) {
                continue;
            }
            if ($this->atEnd()) {
                return true;
            }
            $isSpecifier = $format[$i] === '%' && $i + 1 < $length;
            $matched = $isSpecifier ? $this->specifier($format[++$i]) : $this->take($format[$i]);
            if (! $matched) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-external-mutation-free
     */
    private function specifier(string $spec): bool
    {
        if (isset(self::NUMBERS[$spec])) {
            return $this->number(...self::NUMBERS[$spec]);
        }

        return match ($spec) {
            'f' => $this->fraction(),
            'M' => $this->month(false),
            'b' => $this->month(true),
            'p' => $this->meridiem(),
            'T' => $this->sequence('%H:%i:%s'),
            'r' => $this->sequence('%h:%i:%s %p'),
            'a', 'W' => $this->dayName(),
            'D' => $this->ordinalDay(),
            default => false,
        };
    }

    /**
     * Up to $max digits into one part.
     *
     * @psalm-external-mutation-free
     */
    private function number(string $part, int $max): bool
    {
        $digits = $this->digits($max);
        if ($digits === '') {
            return false;
        }
        $number = (int) $digits;
        if ($part === 'shortYear' || ($part === 'year' && strlen($digits) <= 2)) {
            // 70 to 99 are 19xx, also for %Y with two digits
            $part = 'year';
            $number += $number < 70 ? 2000 : 1900;
        }
        $this->parts[$part] = $number;

        return true;
    }

    /**
     * `%D`: the day with its two letters (1st, 2nd, …), whatever they are.
     *
     * @psalm-external-mutation-free
     */
    private function ordinalDay(): bool
    {
        $isDay = $this->number('day', 2);
        $this->skip(2);

        return $isDay;
    }

    /**
     * `%f`: up to 6 digits of a fraction.
     *
     * @psalm-external-mutation-free
     */
    private function fraction(): bool
    {
        $digits = $this->digits(6);
        $this->micros = Values::fractionMicros($digits);

        return $digits !== '';
    }

    /**
     * @psalm-external-mutation-free
     */
    private function month(bool $short): bool
    {
        $names = array_map(DateFormat::monthName(...), range(1, 12));
        $index = $this->word($short ? self::shortNames($names) : $names);
        $this->parts['month'] = (int) $index + 1;

        return $index !== null;
    }

    /**
     * `%a` / `%W`: a day name, full or short, is read and ignored.
     *
     * @psalm-external-mutation-free
     */
    private function dayName(): bool
    {
        $names = array_map(DateFormat::dayName(...), range(0, 6));

        return $this->word([...$names, ...self::shortNames($names)]) !== null;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     * @psalm-pure
     */
    private static function shortNames(array $names): array
    {
        return array_map(static fn (string $name): string => substr($name, 0, 3), $names);
    }

    /**
     * @psalm-external-mutation-free
     */
    private function meridiem(): bool
    {
        $index = $this->word(['AM', 'PM']);
        $this->afternoon = $index === 1;

        return $index !== null;
    }

    /**
     * @psalm-mutation-free
     */
    private function result(string $format): ?string
    {
        $hour = $this->hour();
        $date = $this->date();
        if ($hour === null || $date === null || $this->parts['minute'] > 59 || $this->parts['second'] > 59) {
            return null;
        }
        $time = sprintf('%02d:%02d:%02d', $hour, $this->parts['minute'], $this->parts['second'])
            . (str_contains($format, '%f') ? sprintf('.%06d', $this->micros) : '');
        if (preg_match(self::TIME_SPECIFIERS, $format) !== 1) {
            return $date;
        }

        return preg_match(self::DATE_SPECIFIERS, $format) === 1 ? $date . ' ' . $time : $time;
    }

    /**
     * The hour of the day, null when out of range; AM and PM need 1 to 12.
     *
     * @psalm-mutation-free
     */
    private function hour(): ?int
    {
        $hour = $this->parts['hour'];
        if ($this->afternoon === null) {
            return $hour <= 23 ? $hour : null;
        }

        return $hour >= 1 && $hour <= 12 ? $hour % 12 + ($this->afternoon ? 12 : 0) : null;
    }

    /**
     * Ranges only, as MariaDB: a day 31 in February passes. A day of the year replaces month and day.
     *
     * @psalm-mutation-free
     */
    private function date(): ?string
    {
        ['year' => $year, 'month' => $month, 'day' => $day, 'dayOfYear' => $dayOfYear] = $this->parts;
        if ($month > 12 || $day > 31) {
            return null;
        }
        if ($dayOfYear > 0) {
            return Temporal::fromDaynr(Calendar::daynr($year, 1, 1) + $dayOfYear - 1, 0, Temporal::DATE, 0)?->format();
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
