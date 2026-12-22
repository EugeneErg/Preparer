<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\ColumnValue;
use EugeneErg\Preparer\Expression\Function\RangeCall;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;

/** What a range or multirange expression holds (docs/ranges.md): the type of its ends. */
final readonly class RangeOf
{
    public function __construct(public ColumnType $element, public bool $multi = false)
    {
    }

    /** The multirange of these ranges' ends; the range of a multirange's. */
    public function multi(bool $multi = true): self
    {
        return new self($this->element, $multi);
    }

    /** The type of the ends in queries: an integer, a decimal, a date, a timestamp or a moment. */
    public function elementType(): SqlType
    {
        return $this->element->sqlType();
    }

    /** Integers and dates: PostgreSQL writes their ranges as [a, b) — [1, 3] is [1, 4). */
    public function discrete(): bool
    {
        return in_array($this->element->kind, [TypeKind::Integer, TypeKind::Date], true);
    }

    /** range<integer>, multirange<datetime(date)>: what the dialects are told. */
    public function option(): string
    {
        return ($this->multi ? 'multirange<' : 'range<') . (new ArrayOf($this->element))->option() . '>';
    }

    public static function parse(string $option): self
    {
        if (preg_match('/^(multi)?range<(.+)>$/', $option, $m) !== 1) {
            throw new \InvalidArgumentException('Not a range: ' . $option);
        }

        return new self(ArrayOf::parse($m[2])->element, $m[1] === 'multi');
    }

    public function identity(): string
    {
        return $this->option();
    }

    /** The range an expression holds: a range column, a value of ours, a range function; null — unknown. */
    public static function of(Expression $expression): ?self
    {
        if ($expression instanceof Field && $expression->source instanceof \EugeneErg\Preparer\Source\Union) {
            $first = $expression->source->first($expression->name);

            return $first === null ? null : self::of($first);
        }

        return match (true) {
            $expression instanceof RangeCall => $expression->of,
            $expression instanceof Aggregate\RangeAgg => $expression->of->multi(),
            $expression instanceof Field && $expression->source instanceof \EugeneErg\Preparer\Source\Unnest => $expression->source->ranges !== null
                && $expression->name !== $expression->source->names[1] ? $expression->source->ranges->multi(false) : null,
            $expression instanceof ValueQuery => self::of($expression->value),
            $expression instanceof ColumnValue => self::column($expression->column),
            $expression instanceof Field && $expression->source instanceof Table => self::column($expression->columnType()),
            default => null,
        };
    }

    private static function column(?ColumnType $type): ?self
    {
        return $type !== null && in_array($type->kind, [TypeKind::Range, TypeKind::MultiRange], true) && $type->element !== null
            ? new self($type->element, $type->kind === TypeKind::MultiRange) : null;
    }
}
