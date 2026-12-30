<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Bytes;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\FunctionCall;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Param;

/**
 * Text that is computed, not kept: by which rules it is compared.
 *
 * CAST(x AS CHAR) has the collation of the connection — by default regardless of case — with the standing of a column's: beside
 * a column of other rules it is an "Illegal mix of collations", beside a string 'ANN' is 'ann'. What JSON functions give is
 * weaker than a column and compared by its code: beside a column by the rules of the column, its index is used; beside
 * anything else case counts.
 *
 * @internal
 */
final class MySqlText
{
    /** The same text with that standing. */
    public static function computed(string $text): string
    {
        return "JSON_UNQUOTE(JSON_QUOTE($text))";
    }

    /**
     * Whether a text has a column in it, whose rules it is compared by; one made of constants only is compared by those of
     * the connection, and there 'Ann' is 'ANN'.
     */
    public static function isRuled(Expression $value): bool
    {
        return match (true) {
            $value instanceof Literal, $value instanceof Param => false,
            $value instanceof Call && $value->fn === Func::Collate => true,
            $value instanceof CaseWhen => array_filter(Bytes::results($value->arguments->toArray()), self::isRuled(...)) !== [],
            $value instanceof Call && $value->fn === Func::Nullif => self::isRuled($value->arguments->toArray()[0]),
            // the last one is what is put in, and says nothing of the rules
            $value instanceof Call && $value->fn === Func::Replace => self::isRuled($value->arguments->toArray()[0]) || self::isRuled($value->arguments->toArray()[1]),
            // of what is no text, it is computed() already: CAST(id AS text)
            $value instanceof FunctionCall => ($texts = array_filter($value->arguments->toArray(), static fn (Expression $e): bool => $e->sqlType() === SqlType::String)) === []
                || array_filter($texts, self::isRuled(...)) !== [],
            default => true,
        };
    }
}
