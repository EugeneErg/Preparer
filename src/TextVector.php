<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

/**
 * A value of PostgreSQL's tsvector (docs/search.md): the words of a text, each with its places (counted in
 * words from 1) and their weights A…D (D is the default, written by none). Read only: the database makes it.
 */
final readonly class TextVector implements \Stringable
{
    /**
     * @param array<string, list<int>> $words a word and its places
     * @param array<string, list<'A'|'B'|'C'|'D'>> $weights a word and the weights of its places, in their order
     */
    private function __construct(public array $words, public array $weights)
    {
    }

    /** From PostgreSQL's text of it: 'cat':2,6A 'grey':1 */
    public static function of(string $text): self
    {
        $words = [];
        $weights = [];

        preg_match_all("/'((?:[^'\\\\]|''|\\\\.)*)'(?::([0-9A-D,]+))?/", $text, $matches, PREG_SET_ORDER);

        foreach ($matches as $m) {
            $word = (string) preg_replace("/''|\\\\(.)/", "'$1", $m[1]);
            $word = str_replace("''", "'", $word);
            $words[$word] = [];
            $weights[$word] = [];

            foreach (($m[2] ?? '') === '' ? [] : explode(',', $m[2]) as $place) {
                $words[$word][] = (int) $place;
                $weight = substr($place, -1);
                $weights[$word][] = in_array($weight, ['A', 'B', 'C'], true) ? $weight : 'D';
            }
        }

        return new self($words, $weights);
    }

    /** As PostgreSQL writes it. */
    public function __toString(): string
    {
        $parts = [];

        foreach ($this->words as $word => $places) {
            $weights = $this->weights[$word] ?? [];
            $parts[] = "'" . str_replace(['\\', "'"], ['\\\\', "''"], (string) $word) . "'" . ($places === [] ? '' : ':' . implode(',', array_map(
                static fn (int $place, int $i): string => $place . (($weights[$i] ?? 'D') === 'D' ? '' : $weights[$i]),
                $places,
                array_keys($places),
            )));
        }

        return implode(' ', $parts);
    }
}
