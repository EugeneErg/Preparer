<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;

/**
 * to_tsvector('simple' | 'russian' | …, text) of the string syntax: the left side of @@ or the part of a full-text index
 * (docs/search.md), nothing else.
 */
final readonly class TextVector extends FunctionCall
{
    public function __construct(public string $language, Expression $text, Expression ...$more)
    {
        parent::__construct($text, ...$more);
    }

    public function identity(): string
    {
        return 'textVector(' . $this->arguments->identity() . ', ' . $this->language . ')';
    }

    public function sqlType(): SqlType
    {
        return SqlType::Unknown;
    }
}
