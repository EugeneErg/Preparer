<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\ColumnValue;
use EugeneErg\Preparer\Expression\Function\RangeCall;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;

/** What a range expression holds (docs/ranges.md): the type of its ends. */
final readonly class RangeOf
{
    public function __construct(public ColumnType $element)
    {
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

    /** range<integer>, range<datetime(date)>: what the dialects are told. */
    public function option(): string
    {
        return 'range<' . (new ArrayOf($this->element))->option() . '>';
    }

    public static function parse(string $option): self
    {
        if (preg_match('/^range<(.+)>$/', $option, $m) !== 1) {
            throw new \InvalidArgumentException('Not a range: ' . $option);
        }

        return new self(ArrayOf::parse($m[1])->element);
    }

    public function identity(): string
    {
        return $this->option();
    }

    /** The range an expression holds: a range column, a value of ours, a range function; null — unknown. */
    public static function of(Expression $expression): ?self
    {
        $type = match (true) {
            $expression instanceof RangeCall => $expression->of->element,
            $expression instanceof ColumnValue => $expression->column->kind === TypeKind::Range ? $expression->column->element : null,
            $expression instanceof Field && $expression->source instanceof Table => self::column($expression->source->getColumns()[$expression->name]->type ?? null),
            default => null,
        };

        return $type === null ? null : new self($type);
    }

    private static function column(?ColumnType $type): ?ColumnType
    {
        return $type !== null && $type->kind === TypeKind::Range ? $type->element : null;
    }
}
