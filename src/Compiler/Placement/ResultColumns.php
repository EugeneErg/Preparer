<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Function\Arithmetic;
use EugeneErg\Preparer\Expression\Function\JsonMember;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Value\RowsText;
use EugeneErg\Preparer\Type\RowsType;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Expression\Function\RowsList;
use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Expression\Bytes;
use EugeneErg\Preparer\Expression\SetOf;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Expression\Aggregate\Avg;
use EugeneErg\Preparer\Expression\Function\Divide;
use EugeneErg\Preparer\Query\CallProcedure;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\CasesOf;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Query\Change;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Schema\ColumnType;

/**
 * What a statement returns: how its values are read into PHP.
 *
 * @internal
 */
final class ResultColumns
{
    /** @return array<string, SqlType|ArrayOf|RangeOf|ColumnType|RowsText> the columns a statement returns: its select list or RETURNING */
    public static function of(Statement $statement): array
    {
        $values = match (true) {
            $statement instanceof SelectQuery => $statement->getSelect(),
            $statement instanceof Change => $statement->getReturning(),
            $statement instanceof CallProcedure => $statement->returned(),
            default => [],
        };

        foreach ($values as $name => $value) {
            if (Field::ofOrder($value->expression)) {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('"%s" is the order of a tree: each database writes it in its own way, it is for ORDER BY only.', $name));
            }
        }

        foreach ($values as $name => $value) {
            if (!$value instanceof RowsType && self::hasRows($value->expression)) {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('"%s" is made of a list of rows: list() is selected as it is, nothing is counted of it.', $name));
            }
        }

        return array_map(static fn (AbstractType $v): SqlType|ArrayOf|RangeOf|ColumnType|RowsText => self::type($v->expression), $values);
    }

    private static function type(Expression $value): SqlType|ArrayOf|RangeOf|ColumnType|RowsText
    {
        if (($rows = self::rows($value)) !== null) {
            return $rows;
        }

        return ArrayOf::of($value)
            ?? RangeOf::of($value) ?? self::ofCases($value) ?? self::unscaled($value)
            ?? (($set = SetOf::of($value)) !== null && $set->values !== [] && $value->sqlType() === SqlType::Set ? ColumnType::set($set->values) : null)
            ?? $value->sqlType();
    }

    /** What the texts of a list of rows are read as. */
    private static function rows(Expression $value): ?RowsText
    {
        if (!$value instanceof RowsList) {
            return $value instanceof Field && ($of = $value->madeOf()) !== null ? self::rows($of) : null;
        }

        $types = $bytes = [];

        foreach ($value->shape->values as $name => $of) {
            $types[$name] = self::type($of->expression);

            if ($types[$name] === SqlType::Unknown) {
                throw new PlacementException(PlacementError::TypeUnknown, sprintf('"%s" of a list of rows: its type is not known, and the database does not tell it there.', $name));
            }

            if (Bytes::of($of->expression)) {
                $bytes[$name] = true;
            }
        }

        return new RowsText($value->shape, $types, $bytes);
    }

    private static function hasRows(Expression $value): bool
    {
        return $value instanceof RowsList || Walk::anyPart($value, self::hasRows(...));
    }

    private static function ofCases(Expression $value): ?ColumnType
    {
        $enum = CasesOf::of($value);

        return $enum === null ? null : ($value->sqlType() === SqlType::Integer ? ColumnType::bigInt() : ColumnType::text())->cases($enum);
    }

    /**
     * An element of an array or an end of a range of numeric(), or what is counted from one (docs/ranges.md):
     * read without zeros after the point, as the whole array or range is — MySQL keeps one scale for a column of
     * every row.
     */
    private static function unscaled(Expression $value): ?ColumnType
    {
        // of as many digits as the database counts: 6 / 3 is 2, not 2.0000…
        if ($value instanceof Divide || $value instanceof Avg || $value instanceof WindowFunction && $value->name === 'AVG') {
            return ColumnType::numeric();
        }

        // what is counted from one is of no set digits too: 1.5 * 2 is 3.0 in PostgreSQL, 3.000… in MySQL — 3 in both
        if ($value instanceof Arithmetic && $value->sqlType() === SqlType::Numeric) {
            foreach ($value->arguments as $argument) {
                if (self::unscaled($argument) !== null) {
                    return ColumnType::numeric();
                }
            }

            return null;
        }

        if ($value instanceof JsonMember) {
            return $value->as->unscaled() ? $value->as : null;
        }

        // UNNEST's value of an array of numeric()
        if ($value instanceof Field && $value->source instanceof Unnest) {
            $of = $value->source->arrayOf($value->name);

            return $of !== null && !$of->nested() && $of->element->unscaled() ? $of->element : null;
        }

        // a number of JSON (->number(), ::numeric): of no set digits as well
        if ($value instanceof Call && $value->fn === Func::JsonNumber) {
            return ColumnType::numeric();
        }

        if (!$value instanceof Call || !in_array($value->fn, [Func::ArrayAt, Func::JsonArrayAt, Func::RangeLower, Func::RangeUpper], true) || $value->option === null) {
            return null;
        }

        $element = in_array($value->fn, [Func::ArrayAt, Func::JsonArrayAt], true)
            ? ArrayOf::parse($value->option)->element
            : RangeOf::parse(explode('|', $value->option)[0])->element;

        return $element->unscaled() ? $element : null;
    }
}
