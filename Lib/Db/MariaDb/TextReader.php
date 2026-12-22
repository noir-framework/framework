<?php

declare(strict_types=1);

namespace Noirapi\Lib\Db\MariaDb;

/**
 * Reads a text from the left, piece by piece: what DateParser's specifiers are made of.
 *
 * @psalm-api
 */
abstract class TextReader
{
    private int $pos = 0;

    /**
     * @psalm-mutation-free
     */
    final protected function __construct(private readonly string $text)
    {
    }

    /**
     * Whether only spaces are left, which are skipped.
     *
     * @psalm-external-mutation-free
     */
    protected function atEnd(): bool
    {
        $this->pos += strspn($this->text, " \t\n\r", $this->pos);

        return $this->pos >= strlen($this->text);
    }

    /**
     * At most $max digits; '' when the text goes on with something else.
     *
     * @psalm-external-mutation-free
     */
    protected function digits(int $max): string
    {
        $digits = substr($this->text, $this->pos, strspn($this->text, '0123456789', $this->pos, $max));
        $this->pos += strlen($digits);

        return $digits;
    }

    /**
     * @psalm-external-mutation-free
     */
    protected function skip(int $count): void
    {
        $this->pos = min(strlen($this->text), $this->pos + $count);
    }

    /**
     * Takes $char when the text goes on with it.
     *
     * @psalm-external-mutation-free
     */
    protected function take(string $char): bool
    {
        $isNext = ($this->text[$this->pos] ?? '') === $char;
        $this->pos += $isNext ? 1 : 0;

        return $isNext;
    }

    /**
     * Takes the first of $words the text goes on with (case-insensitively); its index, or null.
     *
     * @param list<string> $words
     * @psalm-external-mutation-free
     */
    protected function word(array $words): ?int
    {
        foreach ($words as $index => $word) {
            if (strncasecmp(substr($this->text, $this->pos, strlen($word)), $word, strlen($word)) === 0) {
                $this->pos += strlen($word);

                return $index;
            }
        }

        return null;
    }
}
