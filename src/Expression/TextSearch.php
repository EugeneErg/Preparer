<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

/**
 * The text of a full-text search, read as a search box reads it (docs/search.md): words, all of them
 * needed; "a phrase", its words in a row; -word or -"phrase", none of it; `or` between two alternatives.
 * A word with punctuation inside (кот-баюн, bob@example.com) is a phrase of its parts. `or` binds looser
 * than the spaces: `серый кот or мышь` is (серый and кот) or мышь. Nothing to look for finds nothing.
 */
final readonly class TextSearch
{
    /**
     * @param list<list<array{text: string, words: non-empty-list<string>, negated: bool}>> $branches
     *        the alternatives (OR), each the terms all of which hold (AND)
     */
    private function __construct(public string $source, public array $branches)
    {
    }

    public static function parse(string $text): self
    {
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

        return new self($text, $branches);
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
