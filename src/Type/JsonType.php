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
 * value() and exists() are JSON_VALUE and JSON_EXISTS of the SQL standard (docs/functions.md).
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
     * JSON_VALUE(json, path RETURNING type ERROR | NULL ON ERROR): the one scalar at the path, as $type.
     * A string of digits is a number, "true" a boolean, a number has a text; no value (lax) is NULL, JSON null is NULL.
     * Not one scalar, or what does not convert, fails — or is NULL with $nullOnError.
     *
     * @return ($type is SqlType::Integer|SqlType::Numeric|SqlType::Float ? NumericType : ($type is SqlType::String ? StringType : BooleanType))
     */
    public function value(string $path, SqlType $type, bool $nullOnError = false): AbstractType
    {
        if (!in_array($type, [SqlType::Integer, SqlType::Numeric, SqlType::Float, SqlType::String, SqlType::Boolean], true)) {
            throw new InvalidArgumentException('JSON_VALUE returns a number, a string or a boolean.');
        }

        $call = $this->path(Func::JsonValue, $type, $path, ['type' => $type->value, 'null' => $nullOnError]);

        return match ($type) {
            SqlType::Integer, SqlType::Numeric, SqlType::Float => new NumericType($call),
            SqlType::String => new StringType($call),
            default => new BooleanType($call),
        };
    }

    /** JSON_EXISTS(json, path): whether the path finds anything; FALSE ON ERROR (a strict path that fails). */
    public function exists(string $path): BooleanType
    {
        return new BooleanType($this->path(Func::JsonExists, SqlType::Boolean, $path, []));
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

    /** @param array<string, mixed> $option */
    private function path(Func $fn, SqlType $type, string $path, array $option): Call
    {
        $parsed = JsonPath::parse($path);

        return new Call($fn, $type, json_encode(['strict' => $parsed->strict] + $option, JSON_THROW_ON_ERROR), $this->expression, ...array_map(
            static fn (string|int $step): Literal => new Literal($step, is_int($step) ? SqlType::Integer : SqlType::String),
            $parsed->steps,
        ));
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
