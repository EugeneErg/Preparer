<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Expression\Function\UserCall;
use EugeneErg\Preparer\Expression\Function\FunctionValue;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\ColumnValue;
use EugeneErg\Preparer\Expression\Function\TypedValue;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;

/**
 * A value on its way into a column takes the column's type: dates, arrays, ranges, sets, JSON, figures.
 *
 * @internal
 */
final class Into
{
    /** A value written into $column: of its type, which says how it is kept. */
    public static function into(Table $table, string $column, Expression $value): Expression
    {
        if ($value instanceof \EugeneErg\Preparer\Expression\DefaultValue) {
            return $value;
        }

        $definition = $table->getColumns()[$column] ?? null;
        $type = $definition?->type;

        if ($definition?->generated !== null) {
            throw new \InvalidArgumentException(sprintf('"%s" is a generated column: the database computes it, nothing is written into it (docs/ddl.md).', $column));
        }

        // the type said by hand, for a table that is not described: Column::point()->value(…)
        if ($value instanceof TypedValue) {
            $type = $table->typeOf($column, $value->column);
            $value = $value->arguments->toArray()[0];
        } elseif (($type === null || $type->sqlType() === SqlType::Unknown) && $value instanceof Call && in_array($value->fn, [Func::PointValue, Func::PlaneValue], true)) {
            throw new PlacementException(PlacementError::TypeUnknown, sprintf(
                'A figure is written into "%s", a column of unknown type (in set() — Column::point()->value(…)).',
                $column,
            ));
        }

        if (($type === null || $type->sqlType() === SqlType::Unknown) && $value instanceof Literal && $value->instant !== null && !$value->moment) {
            throw self::dateOfUnknown($column, 'written into', 'Column::timestampTz()->value($date) or Column::timestamp()->value($date)');
        }

        \EugeneErg\Preparer\Expression\CasesOf::check($type?->cases, $value, sprintf('"%s"', $column), written: true);
        $of = $type === null ? null : \EugeneErg\Preparer\Expression\ArrayOf::ofColumn($type);

        // a date into a column with a time zone: the same moment, its offset kept (docs/functions.md)
        if ($value instanceof Literal && $type !== null && \EugeneErg\Preparer\Expression\Moment::of(new ColumnValue($type, $value))) {
            $value = $value->asMoment();
        }

        // the day of a date and time: MySQL would round 23:59:59.9 up to the next one
        if ($value instanceof Literal && $type?->kind === TypeKind::Date && is_string($value->value) && preg_match('/^(\d{4}-\d\d-\d\d) \d/', $value->value, $m) === 1) {
            $value = new Literal($m[1], SqlType::DateTime);
        }

        // an array of PHP values takes the column's element type: numbers into decimals stay exact
        if ($of !== null && $value instanceof \EugeneErg\Preparer\Expression\Function\ArrayValue) {
            $value = $value->retyped($of);
        }

        // a range or multirange built of values takes the column's ends: decimals of its scale, int4range's integers
        if ($type !== null && in_array($type->kind, [TypeKind::Range, TypeKind::MultiRange], true) && $type->element !== null) {
            $value = self::rangeInto($value, new \EugeneErg\Preparer\Expression\RangeOf($type->element, $type->kind === TypeKind::MultiRange));
        }

        // a set's values as text ('a,c') or a list (['a', 'c']) into a set column: its bits (docs/set.md)
        if ($type !== null && $type->kind === TypeKind::Set && $value->sqlType() !== SqlType::Set) {
            $setOf = new \EugeneErg\Preparer\Expression\SetOf($type->values);
            $value = match (true) {
                $value instanceof Literal && $value->value === null => $value,
                $value instanceof Literal && is_string($value->value) => \EugeneErg\Preparer\Type\SetType::value($setOf, $value->value)->expression,
                $value instanceof \EugeneErg\Preparer\Expression\Function\ArrayValue => \EugeneErg\Preparer\Type\SetType::value($setOf, array_map(
                    static fn (Expression $e): string => $e instanceof Literal && is_string($e->value) ? $e->value : throw new \InvalidArgumentException('A set is written as its values: a list of strings (docs/set.md).'),
                    $value->arguments->toArray(),
                ))->expression,
                default => throw new \InvalidArgumentException('A set is written as its values: text, a list, or a set (docs/set.md).'),
            };
        }

        // a JSON text into a JSON column: as JSON, its numbers as written (docs/functions.md, JSON numbers)
        if ($value instanceof Literal && is_string($value->value) && $type !== null && $type->kind === TypeKind::Json && !$type->verbatim) {
            $value = new Call(Func::Cast, SqlType::Json, SqlType::Json->value, $value);
        }

        // a figure into a column of points of a plane, or such a point into another: converted (docs/geometry.md)
        if ($type !== null && $type->sqlType()->isFigure()) {
            $value = \EugeneErg\Preparer\Type\GeometryType::into($type, $value);
        }

        // a matrix into an array of arrays of the standard, or such an array into a matrix: converted
        $from = \EugeneErg\Preparer\Expression\ArrayOf::of($value);

        if ($of !== null && $from !== null && $of->nested() && $from->nested() && $of->matrix !== $from->matrix) {
            $value = new \EugeneErg\Preparer\Expression\Function\ArrayCall(Func::ArrayCast, $of, $from->option() . '|' . $of->option(), $value);
        }

        return $type === null ? $value : new ColumnValue($type, $value);
    }

    /**
     * The arguments of a function of the database, each of the type of its parameter.
     *
     * @return list<Expression>
     */
    public static function arguments(UserCall $call): array
    {
        $names = array_map('strval', array_keys($call->function->parameters));

        return array_values(self::parameters($call->function->name, $call->function->parameters, array_combine($names, $call->arguments->toArray())));
    }

    /**
     * @param array<string, Column<\EugeneErg\Preparer\Type\AbstractType>> $parameters
     * @param array<string, Expression> $values
     * @return array<string, Expression>
     */
    public static function parameters(string $routine, array $parameters, array $values): array
    {
        $types = new Table($routine, columns: $parameters);
        $given = [];

        foreach ($values as $name => $value) {
            $given[$name] = self::given($types, (string) $name, $value);
        }

        return $given;
    }

    /** The value a function returns, of the type it says. */
    public static function returned(DbFunction $function, Expression $value): Expression
    {
        return self::given(new Table($function->name, columns: ['returns' => $function->returns]), 'returns', $value);
    }

    /** The value put into a variable of a function (docs/routines.md). */
    public static function typed(ColumnType $type, Expression $value): Expression
    {
        return self::given(new Table('variable', columns: ['value' => Column::of($type)]), 'value', $value);
    }

    private static function given(Table $types, string $name, Expression $value): Expression
    {
        $into = self::into($types, $name, $value);

        return $into instanceof ColumnValue ? new FunctionValue($into->column, $into->arguments->toArray()[0]) : $into;
    }

    /** A range or multirange built of values, of these ends: its ranges too; anything else as it is. */
    private static function rangeInto(Expression $value, \EugeneErg\Preparer\Expression\RangeOf $of): Expression
    {
        if (!$value instanceof \EugeneErg\Preparer\Expression\Function\RangeCall || !in_array($value->fn, [Func::RangeMake, Func::RangeEmpty, Func::MultiMake], true)
            || $value->of->multi !== $of->multi) {
            return $value;
        }

        $bounds = explode('|', (string) $value->option)[1] ?? null;

        return new \EugeneErg\Preparer\Expression\Function\RangeCall($value->fn, $of, $of->option() . ($bounds === null ? '' : '|' . $bounds), ...array_map(
            static fn (Expression $e): Expression => match (true) {
                $value->fn === Func::MultiMake => self::rangeInto($e, $of->multi(false)),
                // ends given as texts are taken for decimals until the column says that they are dates
                $e instanceof Literal && is_string($e->value) && $e->sqlType() === SqlType::Numeric && $of->elementType() === SqlType::DateTime => self::endInto(new Literal($e->value, SqlType::DateTime), $of),
                $e instanceof Literal => self::endInto($e, $of),
                default => $e,
            },
            $value->arguments->toArray(),
        ));
    }

    private static function endInto(Literal $end, \EugeneErg\Preparer\Expression\RangeOf $of): Literal
    {
        return $of->element->timeZone ? $end->asMoment() : $end;
    }

    public static function dateOfUnknown(string $column, string $how, string $say): PlacementException
    {
        return new PlacementException(PlacementError::TypeUnknown, sprintf(
            'A date is %s "%s", a column of unknown type: with a time zone it takes the moment, without — the time on the clock; say which: %s.',
            $how,
            $column,
            $say,
        ));
    }
}
