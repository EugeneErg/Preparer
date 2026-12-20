<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Expression\Function\TextMatch;
use EugeneErg\Preparer\Expression\Function\TextScore;
use EugeneErg\Preparer\Expression\TextSearch;

/**
 * PostgreSQL's tsvector (docs/search.md): words with their places, made in a language. The search is in
 * the same language; where the column says which, another is an error.
 */
final readonly class TextVectorType extends AbstractType
{
    /** Whether the words have what the search asks; NULL has none. */
    public function search(string $search, string $language = 'simple'): BooleanType
    {
        return new BooleanType(new TextMatch(TextSearch::parse($search, $language), $this->expression));
    }

    /** PostgreSQL's ts_rank of the words for the search; 0 for NULL. */
    public function searchRank(string $search, string $language = 'simple'): NumericType
    {
        return new NumericType(new TextScore(TextSearch::parse($search, $language), 'rank', $this->expression));
    }
}
