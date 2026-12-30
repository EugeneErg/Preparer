<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\ArrayCall;
use EugeneErg\Preparer\Expression\Function\ArrayValue;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\Coalesce;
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
        /** An array of arrays kept as PostgreSQL's matrix (docs/arrays.md): its operations go on it as it is. */
        public bool $matrix = false,
    ) {
    }

    /** The same array as an array of arrays of the standard: what a matrix becomes where it may stop being one. */
    public function free(): self
    {
        return new self($this->element, $this->max);
    }

    public function elementType(): SqlType
    {
        $type = $this->element->sqlType();

        return $type === SqlType::Time ? SqlType::String : $type; // kept as their texts of one width: they sort so too
    }

    /** An element taken out, as a value of its own type. */
    public function read(Expression $element): Expression
    {
        return $this->element->sqlType() === SqlType::Time ? new Call(Func::Cast, SqlType::Time, SqlType::Time->value, $element) : $element;
    }

    /** A value as an element is kept: a time of day as its text. */
    public function held(Expression $value): Expression
    {
        return $value->sqlType() === SqlType::Time && $this->element->sqlType() === SqlType::Time
            ? new Call(Func::Format, SqlType::String, DateFormat::ofPhp($this->element->fraction === 0 ? 'H:i:s' : 'H:i:s.u'), $value)
            : $value;
    }

    /** The same elements without a limit: what an operation on an array gives. */
    public function unlimited(): self
    {
        return new self($this->element, matrix: $this->matrix);
    }

    public static function ofColumn(ColumnType $type): ?self
    {
        return $type->kind === TypeKind::Array && $type->element !== null ? new self($type->element, $type->length, $type->matrix) : null;
    }

    /** What an expression of an array holds; null when it is not one, or nothing says (a column without a type). */
    public static function of(Expression $expression): ?self
    {
        if ($expression->sqlType() !== SqlType::Array) {
            return null;
        }

        $of = $expression instanceof Field ? $expression->madeOf() : null;

        if ($of !== null) {
            return self::of($of);
        }

        return match (true) {
            $expression instanceof ArrayValue, $expression instanceof ArrayCall, $expression instanceof ArrayQuery, $expression instanceof \EugeneErg\Preparer\Expression\Aggregate\ArrayAgg => $expression->of,
            $expression instanceof Field && $expression->source instanceof Table
                => ($type = $expression->columnType()) === null ? null : self::ofColumn($type),
            $expression instanceof ValueQuery => self::of($expression->value),
            $expression instanceof Aggregate\AnyValue => self::of($expression->of),
            $expression instanceof OfColumn => self::ofColumn($expression->ofColumn()),
            $expression instanceof Field && $expression->source instanceof \EugeneErg\Preparer\Source\Unnest => $expression->source->elementOf($expression->name),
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
        $type = $element instanceof Field ? $element->columnType() : null;

        if ($type !== null && $type->kind !== TypeKind::Json) {
            return new self(ColumnType::array($type)->element ?? $type);
        }

        // an array of arrays: of what the element array holds
        $inner = self::of($element);

        if ($inner !== null) {
            return new self(ColumnType::array($inner->element));
        }

        return new self(match ($element->sqlType()) {
            SqlType::Integer => ColumnType::bigInt(),
            SqlType::Numeric => ColumnType::numeric(),
            SqlType::Float => ColumnType::double(),
            SqlType::String => ColumnType::text(),
            SqlType::Boolean => ColumnType::boolean(),
            SqlType::DateTime => ColumnType::dateTime(),
            SqlType::Time => $element instanceof OfColumn && $element->ofColumn()->sqlType() === SqlType::Time ? ColumnType::time((int) $element->ofColumn()->fraction) : ColumnType::time(6),
            SqlType::Months => ColumnType::months(),
            SqlType::Duration => ColumnType::duration(),
            SqlType::Interval => ColumnType::interval(),
            default => throw new InvalidArgumentException('An array holds, for now, numbers, strings, booleans and dates (docs/arrays.md).'),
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

        $lists = [];

        foreach ($values as $value) {
            $value = $value instanceof \BackedEnum ? $value->value : $value;

            if (is_array($value)) {
                array_push($lists, ...$value);
            }

            $kinds[match (true) {
                $value === null => 'null',
                is_array($value) => 'array',
                is_int($value) => 'int',
                is_float($value) => 'float',
                is_string($value) => 'string',
                is_bool($value) => 'bool',
                $value instanceof \DateTimeInterface => 'date',
                // an interval: its kind by what it holds — months, time, or both
                $value instanceof \DateInterval => \EugeneErg\Preparer\Value\Intervals::of($value)[0]->value,
                default => throw new InvalidArgumentException('An array element is an integer, a float, a string, a boolean, a date, an interval or null (docs/arrays.md).'),
            }] = true;
        }

        unset($kinds['null']);
        $kinds = array_keys($kinds);
        sort($kinds);

        return new self(match ($kinds) {
            // lists: an array of arrays, of what they all hold
            ['array'] => ColumnType::array(self::ofValues($lists, $strict)->element),
            ['int'] => ColumnType::bigInt(),
            ['float'], ['float', 'int'] => ColumnType::double(),
            ['bool'] => ColumnType::boolean(),
            ['date'] => ColumnType::dateTime(),
            ['months'] => ColumnType::months(),
            ['duration'] => ColumnType::duration(),
            ['duration', 'interval'], ['interval', 'months'], ['duration', 'months'], ['duration', 'interval', 'months'], ['interval'] => ColumnType::interval(),
            ['string'], [] => ColumnType::text(),
            default => $strict ? throw new InvalidArgumentException('An array holds values of one type: ' . implode(', ', $kinds) . ' given.') : ColumnType::text(),
        });
    }

    /** An array of arrays (the standard's T ARRAY ARRAY): its elements are arrays. */
    public function nested(): bool
    {
        return $this->element->kind === TypeKind::Array;
    }

    /** The type of the values at the bottom: the elements, or the elements of the inner arrays, down. */
    public function leaf(): ColumnType
    {
        return $this->nested() ? $this->inner()->leaf() : $this->element;
    }

    /** How deep arrays go: 1 for an array of values, 2 for an array of arrays… */
    public function depth(): int
    {
        return $this->nested() ? 1 + $this->inner()->depth() : 1;
    }

    /** What the elements hold, when they are arrays. */
    public function inner(): self
    {
        return self::ofColumn($this->element) ?? throw new \LogicException('Not an array of arrays.');
    }

    /**
     * The element as a function's option: its SqlType, a decimal's digits after it — numeric(30,2);
     * an array's in array<…> — array<numeric(30,2)>.
     */
    public function option(): string
    {
        $e = $this->element;

        return $this->nested()
            ? ($this->matrix ? 'matrix<' : 'array<') . $this->inner()->option() . '>'
            : $this->elementType()->value . match (true) {
                $e->kind === TypeKind::Decimal => sprintf('(%d,%d)', $e->precision, $e->scale),
                $e->kind === TypeKind::DateTime && $e->timeZone => '(tz)', // a moment, not a wall-clock time
                // what a date and a uuid are written as (JSON, checks) is their own
                $e->kind === TypeKind::Date => '(date)',
                $e->kind === TypeKind::Uuid => '(uuid)',
                $e->kind === TypeKind::Time => '(time' . $e->fraction . ')',
                default => '',
            };
    }

    /** The array an option describes: its elements of the widest type of their kind, a decimal's digits kept. */
    public static function parse(string $option): self
    {
        if (preg_match('/^(array|matrix)<(.+)>$/', $option, $m) === 1) {
            return new self(ColumnType::array(self::parse($m[2])->element), matrix: $m[1] === 'matrix');
        }

        if (preg_match('/^(\w+)(?:\((\d+),(\d+)\)|\((tz|date|uuid|time\d)\))?$/', $option, $m) !== 1) {
            throw new \LogicException('Not an array option: ' . $option);
        }

        return new self(match (SqlType::from($m[1])) {
            SqlType::Integer => ColumnType::bigInt(),
            SqlType::Numeric => isset($m[2], $m[3]) && $m[2] !== '' ? ColumnType::decimal((int) $m[2], (int) $m[3]) : ColumnType::numeric(),
            SqlType::Float => ColumnType::double(),
            SqlType::Boolean => ColumnType::boolean(),
            SqlType::Months => ColumnType::months(),
            SqlType::Duration => ColumnType::duration(),
            SqlType::Interval => ColumnType::interval(),
            SqlType::Json => ColumnType::json(),
            SqlType::DateTime => match ($m[4] ?? '') {
                'date' => ColumnType::date(),
                'tz' => ColumnType::dateTime(timeZone: true),
                default => ColumnType::dateTime(),
            },
            default => match (true) {
                ($m[4] ?? '') === 'uuid' => ColumnType::uuid(),
                str_starts_with($m[4] ?? '', 'time') => ColumnType::time((int) substr($m[4], 4)),
                default => ColumnType::text(),
            },
        });
    }

    /** @return array{SqlType, ?ColumnType} the element type of an option, and the decimal or the moment it names */
    public static function fromOption(string $option): array
    {
        $of = self::parse($option);

        return [$of->elementType(), in_array($of->element->kind, [TypeKind::Decimal, TypeKind::Date, TypeKind::Uuid, TypeKind::Time], true) || $of->element->timeZone ? $of->element : null];
    }

    public function identity(): string
    {
        return $this->option() . '[' . $this->max . ']';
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
