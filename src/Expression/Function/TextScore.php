<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\TextSearch;

/**
 * How well the text answers a search (docs/search.md); 0 for NULL text. $measure 'occurrences': how many
 * times the needed words and phrases of the search are in the text, the same in both databases; 'rank':
 * PostgreSQL's ts_rank, its own (E15 in MySQL).
 */
final readonly class TextScore extends FunctionCall
{
    /** @param 'occurrences'|'rank' $measure */
    public function __construct(public TextSearch $search, public string $measure, Expression $text, Expression ...$more)
    {
        parent::__construct($text, ...$more);
    }

    public function sqlType(): SqlType
    {
        return $this->measure === 'occurrences' ? SqlType::Integer : SqlType::Float;
    }

    public function identity(): string
    {
        return 'textScore:' . $this->measure . '(' . $this->arguments->identity() . ', ' . json_encode($this->search->source) . ', ' . $this->search->language . ')';
    }
}
