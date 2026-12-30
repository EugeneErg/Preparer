<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use BackedEnum;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\Aggregate\AnyValue;
use EugeneErg\Preparer\Expression\Aggregate\Max;
use EugeneErg\Preparer\Expression\Aggregate\Min;
use EugeneErg\Preparer\Expression\Aggregate\Mode;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Unnest;

/**
 * Which PHP enum a value is of: a column described by it, Column::enum(Status::class), and what is one of its values still.
 *
 * @internal
 */
final class CasesOf
{
    private const OF_ROWS = ['LAG', 'LEAD', 'FIRST_VALUE', 'LAST_VALUE', 'NTH_VALUE', 'MIN', 'MAX'];

    /** @return class-string<BackedEnum>|null */
    public static function of(Expression $value): ?string
    {
        return match (true) {
            $value instanceof Literal => $value->case === null ? null : $value->case::class,
            $value instanceof Field && $value->source instanceof Unnest => $value->source->arrayOf($value->name)?->element->cases,
            $value instanceof Call && in_array($value->fn, [Func::ArrayAt, Func::JsonArrayAt], true) => ArrayOf::of($value->arguments->toArray()[0])?->element->cases,
            // a text beside the cases in another part makes texts of them all
            $value instanceof Field && $value->source instanceof Union => self::ofAll(array_values(array_filter(array_map(
                static fn (Rows $part): ?Expression => ($part->getSelect()[$value->name] ?? null)?->expression,
                $value->part === null ? $value->source->parts : [$value->source->parts[$value->part - 1]],
            )))),
            $value instanceof Field => $value->columnType()->cases ?? (($of = $value->madeOf()) === null ? null : self::of($of)),
            $value instanceof OfColumn => $value->ofColumn()->cases,
            $value instanceof ValueQuery => self::of($value->value),
            $value instanceof Min, $value instanceof Max, $value instanceof AnyValue, $value instanceof Mode => $value->value === null ? null : self::of($value->value),
            $value instanceof Coalesce => self::ofAll($value->arguments->toArray()),
            $value instanceof CaseWhen => self::ofAll(array_values(Bytes::results($value->arguments->toArray()))),
            $value instanceof Call && $value->fn === Func::Nullif => self::of($value->arguments->toArray()[0]),
            $value instanceof WindowFunction && in_array($value->name, self::OF_ROWS, true) => self::ofAll(array_values(array_filter([...$value->arguments, $value->default]))),
            default => null,
        };
    }

    /** The case the database has given, of the column $name. */
    public static function read(ColumnType $type, int|float|string|bool $value, string $name): BackedEnum
    {
        $class = $type->cases ?? throw new \LogicException('A column of no enum.');

        return $class::tryFrom($type->kind === TypeKind::Integer ? (int) $value : (string) $value)
            ?? throw new \UnexpectedValueException(sprintf('"%s" is "%s", and %s has no such case.', $name, $value, $class));
    }

    /** Refuses a case of another enum, and a value that is of no case of it: written, it could not be read. */
    public static function check(?string $class, Expression $value, string $of, bool $written = false): void
    {
        if ($class === null || !$value instanceof Literal || $value->value === null || $value->secret) {
            return;
        }

        if ($value->case !== null && !$value->case instanceof $class) {
            throw new \InvalidArgumentException(sprintf('%s is of %s, not of %s.', $of, $class, $value->case::class));
        }

        /** @var class-string<BackedEnum> $class */
        if ($written && $value->case === null && $class::tryFrom(is_int($value->value) ? $value->value : (string) $value->value) === null) {
            throw new \InvalidArgumentException(sprintf('%s is of %s, and it has no case "%s".', $of, $class, $value->value));
        }
    }

    /**
     * @param list<Expression> $values
     *
     * @return class-string<BackedEnum>|null
     */
    private static function ofAll(array $values): ?string
    {
        $values = array_filter($values, static fn (Expression $e): bool => !$e instanceof Literal || $e->value !== null);
        $classes = array_unique(array_map(self::of(...), $values));

        return count($classes) === 1 ? reset($classes) : null; // with a text of its own it is a text
    }
}
