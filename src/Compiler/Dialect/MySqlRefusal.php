<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

/**
 * What fails, and says why.
 *
 * @internal
 */
final class MySqlRefusal
{
    /** PostgreSQL's matrix is its own: MySQL has no arrays but JSON (docs/arrays.md). */
    public static function noMatrix(\EugeneErg\Preparer\Expression\ArrayOf $of): \EugeneErg\Preparer\Expression\ArrayOf
    {
        for ($o = $of; $o !== null; $o = $o->nested() ? $o->inner() : null) {
            if ($o->matrix) {
                throw new PlacementException(PlacementError::FeatureNotSupported, 'A matrix is PostgreSQL\'s own: MySQL keeps arrays of arrays as JSON (docs/arrays.md).');
            }
        }

        return $of;
    }

    public static function flat(): PlacementException
    {
        return new PlacementException(PlacementError::FeatureNotSupported, 'MySQL keeps x and y of a point only, no height nor measure (docs/geometry.md).');
    }

    /** The same where it may be made of constants only: MySQL counts those beforehand, in a branch that is not taken too. */
    public static function when(string $reason, string $type): string
    {
        return self::fail(str_contains($reason, '`') ? $reason : "CONCAT($reason, LEFT(RAND(), 0))", $type);
    }

    /** An expression of $type that fails with $reason, an SQL string, as its text. */
    public static function fail(string $reason, string $type): string
    {
        return match ($type) {
            'SIGNED' => "(UUID_TO_BIN($reason) IS NULL AND NULL)",
            'CHAR' => "HEX(UUID_TO_BIN($reason))", // no collation of its own: MySqlText
            default => "CAST(UUID_TO_BIN($reason) AS $type)",
        };
    }
}
