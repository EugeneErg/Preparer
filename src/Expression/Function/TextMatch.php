<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\TextSearch;

/**
 * Whether the text has what the search asks for (docs/search.md). Text that is NULL has no words: false.
 * PostgreSQL: to_tsvector('simple', text) @@ …; MySQL: MATCH (column) AGAINST (… IN BOOLEAN MODE).
 */
final readonly class TextMatch extends Predicate
{
    /** Several texts are one document whose parts no phrase crosses (title and body). */
    public function __construct(public TextSearch $search, Expression $text, Expression ...$more)
    {
        parent::__construct($text, ...$more);
    }

    public function identity(): string
    {
        return 'textMatch(' . $this->arguments->identity() . ', ' . json_encode($this->search->source) . ', ' . $this->search->language . ')';
    }
}
