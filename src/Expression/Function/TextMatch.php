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
    public function __construct(Expression $text, public TextSearch $search)
    {
        parent::__construct($text);
    }

    public function identity(): string
    {
        return 'textMatch(' . $this->arguments->identity() . ', ' . json_encode($this->search->source) . ', ' . $this->search->language . ')';
    }
}
