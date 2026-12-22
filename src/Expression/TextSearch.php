<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

/**
 * The text of a full-text search, read as a search box reads it (docs/search.md): words, all of them
 * needed; "a phrase", its words in a row; -word or -"phrase", none of it; `or` between two alternatives.
 * A word with punctuation inside (кот-баюн, bob@example.com) is a phrase of its parts. `or` binds looser
 * than the spaces: `серый кот or мышь` is (серый and кот) or мышь. Nothing to look for finds nothing.
 * $language: 'simple' — words as they are; another — a text search configuration of PostgreSQL
 * ('russian', 'english'…): word forms and stop words of that language, PostgreSQL's alone (E15 in MySQL).
 */
final readonly class TextSearch
{
    /**
     * @param list<list<array{text: string, words: non-empty-list<string>, negated: bool}>> $branches
     *        the alternatives (OR), each the terms all of which hold (AND)
     */
    private function __construct(public string $source, public array $branches, public string $language)
    {
    }

    public static function parse(string $text, string $language = 'simple'): self
    {
        $language = self::language($language);
        preg_match_all('/(-?)"([^"]*)"?|(-?)([^\s"]+)/u', $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $branches = [];
        $branch = [];

        foreach ($matches as $m) {
            $quoted = str_contains($m[0], '"');
            $word = (string) ($quoted ? $m[2] : $m[4]);

            $negated = ($quoted ? $m[1] : $m[3]) === '-';

            if (!$quoted && !$negated && strtolower($word) === 'or') {
                if ($branch !== []) {
                    $branches[] = $branch;
                    $branch = [];
                }

                continue;
            }

            $words = self::words($word);

            if ($words !== []) {
                $branch[] = ['text' => $word, 'words' => $words, 'negated' => $negated];
            }
        }

        if ($branch !== []) {
            $branches[] = $branch;
        }

        return new self($text, $branches, $language);
    }

    /** The name of a text search configuration, checked: it is written into the SQL as it is. */
    public static function language(string $language): string
    {
        return preg_match('/^[a-z_][a-z0-9_]*$/', $language) === 1
            ? $language
            : throw new \InvalidArgumentException(sprintf('"%s" is no text search configuration: a name like \'russian\' (docs/search.md).', $language));
    }

    /**
     * The words and phrases the search needs, each once: what occurrences() counts.
     *
     * @return list<non-empty-list<string>>
     */
    public function needed(): array
    {
        $needed = [];

        foreach ($this->branches as $branch) {
            foreach ($branch as $term) {
                if (!$term['negated']) {
                    $needed[implode(' ', array_map(static fn (string $w): string => mb_strtolower($w), $term['words']))] = $term['words'];
                }
            }
        }

        return array_values($needed);
    }

    /** Nothing to look for: no word in it. */
    public function isEmpty(): bool
    {
        return $this->branches === [];
    }

    /** @return list<string> the runs of letters, digits and _ */
    public static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}_]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
