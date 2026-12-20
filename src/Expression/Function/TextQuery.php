<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\TextSearch;

/** websearch_to_tsquery('simple', '…') of the string syntax: the right side of @@ (docs/search.md), nothing else. */
final readonly class TextQuery extends FunctionCall
{
    public function __construct(public TextSearch $search)
    {
        parent::__construct();
    }

    public function sqlType(): SqlType
    {
        return SqlType::Unknown;
    }

    public function identity(): string
    {
        return 'textQuery(' . json_encode($this->search->source) . ', ' . $this->search->language . ')';
    }
}
