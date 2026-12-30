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

    /** What is compared with $peer, chosen or counted with it: its PHP dates are moments or days when $peer is one. */
    public static function met(Expression $value, Expression $peer): Expression
    {
        return match (true) {
            self::of($peer) => self::made($value),
            self::isDay($peer) && ($value instanceof Literal || $value instanceof Param) => $value->asDay(),
            default => $value,
        };
    }

    /** A PHP date met by $peer: a moment or a day when $peer is one. */
    public static function literal(Literal $literal, Expression $peer): Literal
    {
        return match (true) {
            self::of($peer) => $literal->asMoment(),
            self::isDay($peer) => $literal->asDay(),
            default => $literal,
        };
    }

    /** The PHP dates a value is chosen of, CASE … THEN $date, COALESCE(…, $date), as moments: beside one, or written into a column of them. */
    public static function made(Expression $value): Expression
    {
        if ($value instanceof Literal || $value instanceof Param) {
            return $value->asMoment();
        }

        if ($value->sqlType() !== SqlType::DateTime) {
            return $value;
        }

        if ($value instanceof CaseWhen) {
            $arguments = $value->arguments->toArray();

            return new CaseWhen(...array_replace($arguments, array_map(self::made(...), Bytes::results($arguments))));
        }

        return $value instanceof Coalesce ? new Coalesce(...array_map(self::made(...), $value->arguments->toArray())) : $value;
    }

    /** CASE of moments of a table and dates of PHP: moments all. */
    public static function beside(CaseWhen $case): Expression
    {
        return array_filter(Bytes::results($case->arguments->toArray()), self::of(...)) === [] ? $case : self::made($case);
    }

    /** A column of days, or what is made one. */
    private static function isDay(Expression $value): bool
    {
        $type = $value instanceof Field ? $value->columnType() : ($value instanceof OfColumn ? $value->ofColumn() : null);

        return $type?->kind === TypeKind::Date;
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
