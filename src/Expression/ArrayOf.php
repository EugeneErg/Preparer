<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\ArrayCall;
use EugeneErg\Preparer\Expression\Function\ArrayValue;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Expression\Function\ColumnValue;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use InvalidArgumentException;

/**
 * What an array holds (docs/arrays.md): the type of its elements and, from a column, the most of them.
 * An expression of SqlType::Array carries it by what it is: a column of a table, an array built of values,
 * an operation on arrays.
 */
final readonly class ArrayOf
{
    public function __construct(
        public ColumnType $element,
        /** The most elements (ARRAY[n]); null — no limit. */
        public ?int $max = null,
    ) {
    }

    public function elementType(): SqlType
    {
        return $this->element->sqlType();
    }

    /** The same elements without a limit: what an operation on an array gives. */
    public function unlimited(): self
    {
        return new self($this->element);
    }

    public static function ofColumn(ColumnType $type): ?self
    {
        return $type->kind === TypeKind::Array && $type->element !== null ? new self($type->element, $type->length) : null;
    }

    /** What an expression of an array holds; null when it is not one, or nothing says (a column without a type). */
    public static function of(Expression $expression): ?self
    {
        if ($expression->sqlType() !== SqlType::Array) {
            return null;
        }

        return match (true) {
            $expression instanceof ArrayValue, $expression instanceof ArrayCall, $expression instanceof ArrayQuery, $expression instanceof \EugeneErg\Preparer\Expression\Aggregate\ArrayAgg => $expression->of,
            $expression instanceof Field && $expression->source instanceof Table
                => ($column = $expression->source->getColumns()[$expression->name] ?? null) === null ? null : self::ofColumn($column->type),
            $expression instanceof ColumnValue => self::ofColumn($expression->column),
            $expression instanceof Coalesce, $expression instanceof CaseWhen, $expression instanceof Call => self::first($expression->arguments->toArray()),
            default => null,
        };
    }

    /**
     * An array whose elements are values of $element: a column's own type, else the widest of its kind
     * (bigint, decimal(65, 30), double, text, boolean).
     */
    public static function ofElement(Expression $element): self
    {
        if ($element instanceof Field && $element->source instanceof Table) {
            $column = $element->source->getColumns()[$element->name] ?? null;

            if ($column !== null && $column->type->kind !== TypeKind::Array) {
                return new self(ColumnType::array($column->type)->element ?? $column->type);
            }
        }

        return new self(match ($element->sqlType()) {
            SqlType::Integer => ColumnType::bigInt(),
            SqlType::Numeric => ColumnType::decimal(65, 30),
            SqlType::Float => ColumnType::double(),
            SqlType::String => ColumnType::text(),
            SqlType::Boolean => ColumnType::boolean(),
            default => throw new InvalidArgumentException('An array holds, for now, numbers, strings and booleans (docs/arrays.md).'),
        });
    }

    /**
     * The element type that holds these PHP values: integers — bigint, any float among numbers — double
     * precision, strings — text, booleans — boolean. Mixed kinds are refused: an array holds one type —
     * unless $strict is false, for a value going into a column, which then gives the type (text until then).
     *
     * @param array<mixed> $values
     */
    public static function ofValues(array $values, bool $strict = true): self
    {
        $kinds = [];

        foreach ($values as $value) {
            $kinds[match (true) {
                $value === null => 'null',
                is_int($value) => 'int',
                is_float($value) => 'float',
                is_string($value) => 'string',
                is_bool($value) => 'bool',
                default => throw new InvalidArgumentException('An array element is an integer, a float, a string, a boolean or null (docs/arrays.md).'),
            }] = true;
        }

        unset($kinds['null']);
        $kinds = array_keys($kinds);
        sort($kinds);

        return new self(match ($kinds) {
            ['int'] => ColumnType::bigInt(),
            ['float'], ['float', 'int'] => ColumnType::double(),
            ['bool'] => ColumnType::boolean(),
            ['string'], [] => ColumnType::text(),
            default => $strict ? throw new InvalidArgumentException('An array holds values of one type: ' . implode(', ', $kinds) . ' given.') : ColumnType::text(),
        });
    }

    /** The element as a function's option: its SqlType, a decimal's digits after it — numeric(30,2). */
    public function option(): string
    {
        $e = $this->element;

        return $this->elementType()->value . ($e->kind === \EugeneErg\Preparer\Schema\TypeKind::Decimal ? sprintf('(%d,%d)', $e->precision, $e->scale) : '');
    }

    /** @return array{SqlType, ?ColumnType} the element type of an option, and the decimal it names */
    public static function fromOption(string $option): array
    {
        if (preg_match('/^(\w+)(?:\((\d+),(\d+)\))?$/', $option, $m) !== 1) {
            throw new \LogicException('Not an array option: ' . $option);
        }

        return [SqlType::from($m[1]), isset($m[2], $m[3]) && $m[2] !== '' ? ColumnType::decimal((int) $m[2], (int) $m[3]) : null];
    }

    public function identity(): string
    {
        $e = $this->element;

        return $e->kind->name . ':' . $e->bytes . ':' . $e->length . ':' . $e->precision . ':' . $e->scale . '[' . $this->max . ']';
    }

    /** @param list<Expression> $arguments */
    private static function first(array $arguments): ?self
    {
        foreach ($arguments as $argument) {
            $of = self::of($argument);

            if ($of !== null) {
                return $of->unlimited();
            }
        }

        return null;
    }
}
