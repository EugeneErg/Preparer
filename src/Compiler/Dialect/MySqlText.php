<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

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
}
