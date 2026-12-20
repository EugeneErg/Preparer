<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateTimeInterface;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Sql;
use InvalidArgumentException;
use LogicException;

/**
 * A JSON value: a json / jsonb / JSON column, text read as JSON (->json()), Sql::json($phpValue).
 * Whatever the storage, it is read as JSON in the query: text that is not JSON fails in the database.
 * get(), number(), bool(), kind() mean what ->, ::numeric, ::boolean, jsonb_typeof mean in PostgreSQL;
 * path() is a path of the SQL standard, read by JSON_VALUE and JSON_EXISTS (docs/functions.md).
 */
final readonly class JsonType extends AbstractType
{
    /** A member by key or an element by index (from 0): ->get('user', 'tags', 0). NULL when there is none. */
    public function get(string|int ...$path): self
    {
        if ($path === []) {
            return $this;
        }

        return new self(new Call(Func::JsonGet, SqlType::Json, null, $this->expression, ...array_map(
            static fn (string|int $step): Literal => is_int($step) && $step < 0
                ? throw new InvalidArgumentException('A JSON index counts from 0.')
                : new Literal($step, is_int($step) ? SqlType::Integer : SqlType::String),
            array_values($path),
        )));
    }

    /** (json)::numeric of PostgreSQL: a JSON number; another kind of value, JSON null too, fails. */
    public function number(): NumericType
    {
        return new NumericType(new Call(Func::JsonNumber, SqlType::Numeric, null, $this->expression));
    }

    /** (json)::boolean of PostgreSQL: true / false; another kind of value, JSON null too, fails. */
    public function bool(): BooleanType
    {
        return new BooleanType(new Call(Func::JsonBool, SqlType::Boolean, null, $this->expression));
    }

    /**
     * A JSON array as an array of $element (docs/arrays.md): ->asArray(ColumnType::integer()),
     * ->asArray(ColumnType::array(ColumnType::text())) for an array of arrays. As number() does, it fails on
     * what is not one: a value that is no array (JSON null too), an element of another kind — a string
     * among numbers, 1.5 for an integer, a date not written "2026-01-02", a time with a zone for a time
     * without one, or without a zone for a moment (written as toJson() writes them). JSON null in it is NULL.
     * A Column gives the elements their type for PHPStan: ->asArray(Column::integer()).
     *
     * @template E of AbstractType
     * @param \EugeneErg\Preparer\Schema\Column<E>|\EugeneErg\Preparer\Schema\ColumnType $element
     * @return ($element is \EugeneErg\Preparer\Schema\Column<E> ? ArrayType<E> : ArrayType<AbstractType>)
     */
    public function asArray(\EugeneErg\Preparer\Schema\Column|\EugeneErg\Preparer\Schema\ColumnType $element): ArrayType
    {
        $element = $element instanceof \EugeneErg\Preparer\Schema\Column ? $element->type : $element;
        \EugeneErg\Preparer\Schema\ColumnType::array($element); // refuses an element an array cannot hold
        $of = new \EugeneErg\Preparer\Expression\ArrayOf($element);

        return new ArrayType(new \EugeneErg\Preparer\Expression\Function\ArrayCall(Func::ArrayFromJson, $of, $of->option(), $this->expression));
    }

    /** A path of the SQL standard from this value: ->path('user', 'age')->value(SqlType::Integer), ->exists(). */
    public function path(string|int ...$steps): JsonPath
    {
        return new JsonPath($this->expression, array_values($steps));
    }

    /** 'object', 'array', 'string', 'number', 'boolean' or 'null' (JSON null); NULL when there is no value. */
    public function kind(): StringType
    {
        return new StringType(new Call(Func::JsonKind, SqlType::String, null, $this->expression));
    }

    /**
     * Equal as JSON: 1 = 1.0, the order of keys does not matter, "1" is not 1.
     * A PHP value is the JSON it encodes to: 'a' is the string "a", ['a' => 1] an object.
     *
     * @param AbstractType|array<mixed>|int|float|string|bool|DateTimeInterface $value
     */
    public function equals(AbstractType|array|int|float|string|bool|DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new Equals($this->expression, $this->operand($value)));
    }

    /** @param AbstractType|array<mixed>|int|float|string|bool|DateTimeInterface $value */
    public function notEquals(AbstractType|array|int|float|string|bool|DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new NotEquals($this->expression, $this->operand($value)));
    }

    public function between(
        AbstractType|int|float|string|DateTimeInterface $low,
        AbstractType|int|float|string|DateTimeInterface $high,
    ): BooleanType {
        throw new LogicException('JSON values have no order: compare ->number() or ->string().');
    }

    /** @param AbstractType|array<mixed>|int|float|string|bool|DateTimeInterface $value */
    protected function operand(AbstractType|array|int|float|string|bool|DateTimeInterface $value): Expression
    {
        return match (true) {
            $value instanceof self => $value->expression,
            $value instanceof AbstractType => throw new InvalidArgumentException(
                'A JSON value is compared with JSON: ->json() reads text as JSON, Sql::json() makes it of a PHP value.',
            ),
            $value instanceof DateTimeInterface => throw new InvalidArgumentException('JSON has no dates: compare ->string().'),
            default => Sql::json($value)->expression,
        };
    }
}
