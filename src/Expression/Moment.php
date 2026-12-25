<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Expression\Aggregate\Max;
use EugeneErg\Preparer\Expression\Aggregate\Min;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\Function\Call;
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
            $expression instanceof Field && $expression->source instanceof Table => self::type($expression->columnType()),
            $expression instanceof OfColumn => self::type($expression->ofColumn()),
            $expression instanceof Call && in_array($expression->fn, [Func::ArrayAt, Func::JsonArrayAt], true) && $expression->option !== null
                => !($of = ArrayOf::parse(explode('|', $expression->option)[0]))->nested() && self::type($of->element),
            $expression instanceof Field && $expression->source instanceof Unnest => self::unnested($expression),
            default => false,
        };
    }

    /**
     * The same where it has to be known, of what is computed too: true — a moment, false — a time on some clock, null — not known.
     */
    public static function known(Expression $value): ?bool
    {
        $first = static fn (Expression ...$of): ?bool => array_reduce(
            array_values(array_filter($of, static fn (Expression $e): bool => !$e instanceof Literal || $e->value !== null)),
            static fn (?bool $all, Expression $e): ?bool => $all ?? self::known($e),
        );

        return match (true) {
            self::of($value), $value instanceof Now => true,
            $value instanceof Literal => $value->type === SqlType::DateTime ? $value->moment : null,
            $value instanceof Field && $value->source instanceof Table => $value->columnType() === null ? null : false,
            $value instanceof OfColumn => $value->ofColumn()->sqlType() === SqlType::DateTime ? false : null,
            $value instanceof Coalesce => $first(...$value->arguments->toArray()),
            $value instanceof CaseWhen => $first(...array_values(array_filter($value->arguments->toArray(), static fn (Expression $e): bool => $e->sqlType() === SqlType::DateTime))),
            $value instanceof Call => match ($value->fn) {
                Func::DateTrunc, Func::AddInterval, Func::Greatest, Func::Least, Func::Nullif => $first(...$value->arguments->toArray()),
                Func::Cast, Func::CurrentDate => $value->type === SqlType::DateTime ? false : null,
                default => null,
            },
            $value instanceof Min, $value instanceof Max, $value instanceof Aggregate\AnyValue => $value->value === null ? null : self::known($value->value),
            default => null,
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
