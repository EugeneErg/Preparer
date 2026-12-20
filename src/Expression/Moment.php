<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\ColumnValue;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Unnest;

/**
 * Whether an expression is a moment — a column with a time zone (timestamptz, MySQL's TIMESTAMP), an element
 * of an array of them: a date of PHP met there is written with its offset (docs/functions.md), so that it is
 * the same moment whatever the session's zone. Elsewhere a date is its time on its own clock.
 *
 * @internal
 */
final class Moment
{
    public static function of(Expression $expression): bool
    {
        return match (true) {
            $expression instanceof Field && $expression->source instanceof Table
                => self::type($expression->source->getColumns()[$expression->name]->type ?? null),
            $expression instanceof ColumnValue => self::type($expression->column),
            $expression instanceof Call && $expression->fn === Func::ArrayAt && $expression->option !== null
                => !($of = ArrayOf::parse(explode('|', $expression->option)[0]))->nested() && self::type($of->element),
            $expression instanceof Field && $expression->source instanceof Unnest => self::unnested($expression),
            default => false,
        };
    }

    /** A PHP date met by $peer: a moment when $peer is one. */
    public static function literal(Literal $literal, Expression $peer): Literal
    {
        return self::of($peer) ? $literal->asMoment() : $literal;
    }

    private static function type(?ColumnType $type): bool
    {
        return $type !== null && $type->kind === TypeKind::DateTime && $type->timeZone;
    }

    private static function unnested(Field $field): bool
    {
        $source = $field->source;

        return $source instanceof Unnest && ($of = $source->arrayOf($field->name)) !== null && !$of->nested() && self::type($of->element);
    }
}
