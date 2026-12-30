<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Type\ArrayType;
use EugeneErg\Preparer\Type\GeometryType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Type\TimeType;
use LogicException;

/**
 * CAST(x AS type) (docs/functions.md, Conversions). Of a known type it means the same in every dialect: what is no
 * value of the new type fails. A column of unknown type is cast by the database's own rules, where the query is the
 * same whatever is in it (to a boolean — by its text, the same in both); where it is not (addresses, arrays…), the
 * type is asked for (E14).
 *
 * The option of Func::Cast is the behaviour of the new type and, after a colon, its details:
 * integer[:bytes[!]] (! — a wider integer, to be checked), numeric[:precision,scale], float[:bytes],
 * string[:length], datetime[:fraction | :date], time[:fraction].
 *
 * @internal
 */
final class Cast
{
    /**
     * The parts of a || b: the standard joins texts only, databases also what is none, each writing it its own way (TRUE is
     * 'true' and 1). It is made a text first, as CAST(x AS text) does.
     *
     * @return list<Expression>
     */
    public static function texts(Expression ...$parts): array
    {
        return array_map(
            static fn (Expression $part): Expression => in_array($part->sqlType(), [SqlType::String, SqlType::Unknown, SqlType::Json], true) || $part instanceof Literal && $part->value === null
                ? $part
                : self::of($part, ColumnType::text()),
            array_values($parts),
        );
    }

    public static function of(Expression $value, ColumnType $to): Expression
    {
        // the text of a number is as it is written: a database would write 1.5 with all the digits of its type
        if ($value instanceof Literal && !$value->secret && !is_bool($value->value) && $value->type !== SqlType::String && $to->sqlType() === SqlType::String
            && in_array($value->type, [SqlType::Integer, SqlType::Numeric], true) && preg_match('/^-?\d+(\.\d+)?$/D', $text = (string) $value->value) === 1) {
            $value = new Literal($text);
        }

        // of a text known to be a day or a time it is DATE '…', TIMESTAMP '…', TIME '…'; the database says what is wrong with others
        if ($value instanceof Literal && !$value->secret && $value->type === SqlType::String && is_string($value->value) && ($known = self::written($value->value, $to)) !== null) {
            return $known;
        }

        $from = $value->sqlType();
        $target = self::target($to);
        $type = $to->sqlType();

        if ($from === SqlType::Unknown) {
            return match ($type) {
                SqlType::Integer, SqlType::Numeric, SqlType::Float, SqlType::String, SqlType::Boolean, SqlType::DateTime, SqlType::Time, SqlType::Json => new Call(Func::Cast, $type, $target, $value),
                default => throw new PlacementException(PlacementError::TypeUnknown, sprintf(
                    '%s is made %s: how, depends on what it is now.',
                    $value instanceof Field ? '"' . $value->name . '", a column of unknown type,' : 'A value of unknown type',
                    self::name($to),
                )),
            };
        }

        // a point of a plane and a figure of the standard (docs/geometry.md)
        if ($type === SqlType::Point || $type === SqlType::Geometry) {
            return match (true) {
                !$from->isFigure(), $type === SqlType::Point && !in_array($from, [SqlType::Point, SqlType::Geometry], true) => throw self::none($from, $to),
                $type === SqlType::Point => GeometryType::toPoint($value),
                default => GeometryType::asFigure($value),
            };
        }

        if ($from === SqlType::Array && $to->kind === TypeKind::Array && $to->element !== null) {
            return (new ArrayType($value))->cast($to->element)->expression;
        }

        if ($from === $type && in_array($type, [SqlType::Boolean, SqlType::Json, SqlType::Inet], true)) {
            return $value;
        }

        if ($from === SqlType::Json) {
            $json = new JsonType($value);

            return match ($type) {
                SqlType::Integer, SqlType::Numeric, SqlType::Float => $target === SqlType::Numeric->value ? $json->number()->expression : self::of($json->number()->expression, $to),
                SqlType::Boolean => $json->bool()->expression,
                SqlType::String => new Call(Func::Cast, $type, $target, $value),
                default => throw self::none($from, $to),
            };
        }

        $numbers = [SqlType::Integer, SqlType::Numeric, SqlType::Float];
        $possible = match ($type) {
            SqlType::Integer, SqlType::Numeric, SqlType::Float, SqlType::Boolean => [...$numbers, SqlType::String, SqlType::Boolean],
            SqlType::String => [...$numbers, SqlType::String, SqlType::Boolean, SqlType::DateTime, SqlType::Time, SqlType::Inet],
            SqlType::Time => [SqlType::String, SqlType::DateTime, SqlType::Time],
            SqlType::DateTime => [SqlType::String, SqlType::DateTime],
            default => [SqlType::String], // JSON, an address: of their text
        };

        if (!in_array($from, $possible, true)) {
            throw self::none($from, $to);
        }

        // a wider integer into a narrower one: MySQL would not notice
        $bytes = $value instanceof Field && $from === SqlType::Integer ? $value->columnType()?->bytes : null;

        if ($type === SqlType::Integer && $bytes !== null && $bytes > (int) $to->bytes) {
            $target = SqlType::Integer->value . ':' . $to->bytes . '!';
        }

        // a boolean is 1 or 0 in every number (PostgreSQL casts one to integer only)
        if ($from === SqlType::Boolean && in_array($type, $numbers, true)) {
            $value = new CaseWhen(self::typed($value), new Literal(1), new Not(self::typed($value)), new Literal(0));
        }

        return new Call(Func::Cast, $type, $target, self::typed($value));
    }

    /** A value given by PHP goes as a parameter, a text to the database: said to be what it is first. 2.5 is a decimal. */
    private static function typed(Expression $value): Expression
    {
        if (!$value instanceof Param && (!$value instanceof Literal || $value->value === null)) {
            return $value;
        }

        $type = $value->sqlType();

        if ($type === SqlType::Float && $value instanceof Literal && abs((float) $value->value) < 1e30) {
            $type = SqlType::Numeric;
        }

        return in_array($type, [SqlType::Numeric, SqlType::Float, SqlType::Boolean], true) ? new Call(Func::Cast, $type, $type->value, $value) : $value;
    }

    private static function written(string $text, ColumnType $to): ?Literal
    {
        if ($to->timeZone || $to->kind !== TypeKind::Date && $to->fraction !== 6) {
            return null;
        }

        $isDay = preg_match('/^(\d{4})-(\d\d)-(\d\d)( ([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,6})?)?$/D', $text, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);

        return match ($to->kind) {
            TypeKind::Date => $isDay && !isset($m[4]) ? new Literal($text, SqlType::DateTime, written: 'date') : null,
            TypeKind::DateTime => $isDay && isset($m[4]) ? new Literal($text, SqlType::DateTime, written: 'timestamp') : null,
            TypeKind::Time => TimeType::isText($text) ? new Literal(TimeType::text($text), SqlType::Time, written: 'time') : null,
            default => null,
        };
    }

    private static function target(ColumnType $to): string
    {
        $type = $to->sqlType()->value;

        return match ($to->kind) {
            TypeKind::Integer => $to->unsigned
                ? throw new LogicException('A conversion makes signed integers: Column::integer(), Column::bigInt(); unsigned is a column.')
                : $type . ($to->bytes === 4 ? '' : ':' . $to->bytes),
            TypeKind::Decimal => $type . ($to->unscaled() ? '' : ":$to->precision,$to->scale"),
            TypeKind::Float => $type . ($to->bytes === 4 ? ':4' : ''),
            TypeKind::String => $to->bytes !== null || $to->fixed
                ? throw self::unsupported($to)
                : $type . ($to->length === null ? '' : ':' . $to->length),
            TypeKind::Date => $type . ':date',
            TypeKind::DateTime => $to->timeZone
                ? throw new LogicException('A conversion makes a date and time without a zone: Column::timestamp(). A moment needs to know whose clock it was.')
                : $type . ($to->fraction === null || $to->fraction === 6 ? '' : ':' . $to->fraction),
            TypeKind::Time => $to->timeZone
                ? throw new LogicException('A conversion makes a time of day without a zone: Column::time().')
                : $type . ($to->fraction === 6 ? '' : ':' . $to->fraction),
            TypeKind::Geometry => $to->shape !== null || $to->srid !== null || $to->dimension !== \EugeneErg\Preparer\Enum\Dimension::Any
                ? throw new LogicException('A figure is converted to Column::geometry() or Column::point(); its dimension is said by $table->column(…) (docs/geometry.md).')
                : $type,
            TypeKind::Point, TypeKind::Boolean, TypeKind::Json, TypeKind::Inet, TypeKind::Array => $type,
            default => throw self::unsupported($to),
        };
    }

    private static function unsupported(ColumnType $to): LogicException
    {
        return new LogicException(sprintf('Nothing is converted to %s: to() makes numbers, text, booleans, dates, times, JSON, addresses, arrays and points (docs/functions.md).', self::name($to)));
    }

    private static function none(SqlType $from, ColumnType $to): LogicException
    {
        return new LogicException(sprintf('%s is not converted to %s (docs/functions.md).', ucfirst(strtolower($from->name)), self::name($to)));
    }

    private static function name(ColumnType $to): string
    {
        return strtolower($to->kind->name);
    }
}
