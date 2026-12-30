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
use EugeneErg\Preparer\Expression\JsonMembers;
use EugeneErg\Preparer\Expression\JsonPatch;
use EugeneErg\Preparer\Expression\JsonShape;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\Function\ArrayCall;
use EugeneErg\Preparer\Schema\ColumnType;
use InvalidArgumentException;
use LogicException;

/**
 * A JSON value: a json / jsonb / JSON column, text read as JSON (->json()), Sql::json($phpValue).
 * Whatever the storage, it is read as JSON in the query: text that is not JSON fails in the database.
 * get(), number(), bool(), kind() mean what ->, ::numeric, ::boolean, jsonb_typeof mean in PostgreSQL;
 * path() is a path of the SQL standard, read by JSON_VALUE and JSON_EXISTS (docs/functions.md).
 *
 * @template TColumns of array<string, Column<AbstractType>> = array<string, Column<AbstractType>> the members said in Column::json([…])
 */
final readonly class JsonType extends AbstractType
{
    /**
     * A member by key or an element by index (from 0): ->get('user', 'tags', 0). NULL when there is none. A key or an index
     * may be counted: ->get($user->lang), ->get('items', $o->n->minus(1)).
     */
    public function get(string|int|StringType|NumericType ...$path): self
    {
        if ($path === []) {
            return $this;
        }

        return new self(new Call(Func::JsonGet, SqlType::Json, null, $this->expression, ...array_map(
            static fn (string|int|StringType|NumericType $step): Expression => match (true) {
                $step instanceof AbstractType => self::key($step)->expression,
                is_int($step) && $step < 0 => throw new InvalidArgumentException('A JSON index counts from 0.'),
                default => new Literal($step, is_int($step) ? SqlType::Integer : SqlType::String),
            },
            array_values($path),
        )));
    }

    /** @internal a value that names a member or an element */
    public static function key(AbstractType $key): StringType|NumericType
    {
        return match (true) {
            // given later, it may be below 0, which a number written in the query is not: counted, it is looked at
            $key instanceof NumericType && $key->expression instanceof Param && $key->expression->type === SqlType::Integer => $key->plus(0),
            $key instanceof StringType, $key instanceof NumericType && $key->expression->sqlType() === SqlType::Integer => $key,
            default => throw new InvalidArgumentException(sprintf(
                'A key of JSON is a text, an index is a whole number; %s is given.%s',
                $key->expression->sqlType()->value,
                match ($key->expression->sqlType()) {
                    SqlType::Unknown => ' Say its type: Sql::param(\'key\', SqlType::String), $table->getString(\'key\').',
                    SqlType::Numeric, SqlType::Float => ' Whole: ->toInteger(), CAST(x AS integer).',
                    default => '',
                },
            )),
        };
    }

    /**
     * A member described in Column::json(['name' => Column::text()]), as a value of its type: NULL when it is not there or is
     * JSON null, a failure when it is of another kind.
     */
    public function __get(string $member): AbstractType
    {
        $members = JsonMembers::of($this->expression);

        return JsonMembers::read($this->expression, $member, $members[$member] ?? throw new InvalidArgumentException(sprintf(
            'The JSON has no member "%s" described%s: say it here, ->column(\'%1$s\', Column::text()), or in the table, Column::json([\'%1$s\' => Column::text()]).',
            $member,
            $members === [] ? '' : ', only ' . implode(', ', array_keys($members)),
        )));
    }

    public function __isset(string $member): bool
    {
        return isset(JsonMembers::of($this->expression)[$member]);
    }

    /**
     * A member as a value of the type said here, as $table->column() says it of a column:
     *
     *     $o->data->column('client', Column::json(['name' => Column::text()]))->name
     *     $o->data->column($user->lang, Column::text())       // the name is counted
     *
     * @template T of AbstractType
     * @param Column<T> $type
     * @return T
     */
    public function column(string|StringType $member, Column $type): AbstractType
    {
        if ($member instanceof StringType) {
            /** @var T */
            return JsonMembers::read($this->expression, $member->expression, $type->type);
        }

        $described = JsonMembers::of($this->expression)[$member] ?? null;

        if ($described !== null && $described != $type->type && ($described->kind !== TypeKind::Json || $described->members !== [])) {
            throw new InvalidArgumentException(sprintf('The member "%s" is described with another type: take it as it is, ->%1$s.', $member));
        }

        /** @var T */
        return JsonMembers::read($this->expression, $member, $type->type);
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

    /**
     * A path of the SQL standard from this value: ->path('user', 'age')->value(SqlType::Integer), ->exists();
     * JsonStep::Each is its [*], each element: ->path('items', JsonStep::Each, 'price')->query(JsonWrapper::Unconditional).
     */
    public function path(string|int|\EugeneErg\Preparer\Enum\JsonStep ...$steps): JsonPath
    {
        return new JsonPath($this->expression, array_values($steps));
    }

    /**
     * Whether all of this is in the JSON, and whatever else — @> of PostgreSQL:
     *
     *     $o->data->contains(['vip' => true, 'to' => ['city' => 'Haifa'], 'tags' => ['new']])
     *
     * An object has these members, a list these elements, in any order. A list is not its element: ['tags' => 'new'] is not
     * in {"tags": ["new"]}; only of the JSON itself, ["new", "old"], it is asked so, ->contains('new'). In MySQL what is
     * looked for is written in the query: values of columns in it, not whole JSON of a column.
     *
     * @template TOther of array<string, Column<AbstractType>>
     *
     * @param self<TOther>|array<mixed>|int|float|string|bool|null $value
     */
    public function contains(self|array|int|float|string|bool|null $value): BooleanType
    {
        $value = match (true) {
            $value instanceof self => $value->expression,
            is_array($value) => (new JsonPatch($this->expression))->some($value),
            default => Sql::json($value)->expression,
        };
        $shape = JsonShape::of($value);

        return new BooleanType(new Call(Func::JsonContains, SqlType::Boolean, $shape === null ? null : json_encode($shape, JSON_THROW_ON_ERROR), $this->expression, $value));
    }

    /**
     * The same JSON with what the array names set, and all the rest as it was:
     *
     *     $o->data->merge(['client' => 'x', 'to' => ['zip' => '5'], 'items' => [1 => ['price' => 10]]])
     *
     * An array goes inside, Sql::json([…]) is written whole; a PHP list is written whole too. [1 => …] is the first element
     * of a list described with Column::array(), "{$o->n}" => … the one an expression says. A member that is not there is
     * added, an object that is not there is made, of NULL too; an element that is not there fails. null writes JSON null.
     *
     * JSON is joined as || of PostgreSQL does it: of two objects one with the members of both, the other's instead of its
     * own, whole; else one array of the elements of both, what is not an array as one element.
     *
     * @param AbstractType|array<mixed>|int|float|string|bool|DateTimeInterface|\BackedEnum $value
     * @return static
     */
    public function merge(AbstractType|array|int|float|string|bool|DateTimeInterface|\BackedEnum $value): static
    {
        if (is_array($value)) {
            return $value !== [] && array_is_list($value) && JsonMembers::of($this->expression) === []
                ? throw new InvalidArgumentException('merge() names what is set, [\'name\' => …]; a list is joined as JSON, ->merge(Sql::json([…])).')
                : new static((new JsonPatch($this->expression))->merge($value)->expression());
        }

        return new static(new Call(Func::JsonMerge, SqlType::Json, null, $this->expression, $this->operand($value)));
    }

    /**
     * The same JSON without a member or an element, by the way of ->get(): ->remove('to', 'zip'), ->remove('tags', 0). What is
     * not there changes nothing; of a single value, a string or a number, nothing is taken: it fails.
     */
    public function remove(string|int|StringType|NumericType $step, string|int|StringType|NumericType ...$path): static
    {
        $way = $this->get($step, ...array_values($path))->expression;

        return new static(new Call(Func::JsonRemove, SqlType::Json, null, ...($way instanceof Call ? $way->arguments->toArray() : throw new \LogicException('No way.'))));
    }

    /** Without the members that are JSON null, at any depth; those of lists stay. */
    public function stripNulls(): static
    {
        return new static(new Call(Func::JsonStripNulls, SqlType::Json, null, $this->expression));
    }

    /** How many elements the list has; JSON of another kind fails. */
    public function length(): NumericType
    {
        return new NumericType(new Call(Func::JsonLength, SqlType::Integer, null, $this->expression));
    }

    /**
     * The names of the object's members, the shorter first, then by the alphabet; JSON of another kind fails.
     *
     * @return ArrayType<StringType>
     */
    public function keys(): ArrayType
    {
        /** @var ArrayType<StringType> of its own column type */
        return new ArrayType(new ArrayCall(Func::JsonKeys, new ArrayOf(ColumnType::text()), null, $this->expression));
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
     * @param AbstractType|array<mixed>|int|float|string|bool|DateTimeInterface|\BackedEnum $value
     */
    public function equals(AbstractType|array|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new Equals($this->expression, $this->operand($value)));
    }

    /** @param AbstractType|array<mixed>|int|float|string|bool|DateTimeInterface|\BackedEnum $value */
    public function notEquals(AbstractType|array|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new NotEquals($this->expression, $this->operand($value)));
    }

    public function between(
        AbstractType|int|float|string|DateTimeInterface $low,
        AbstractType|int|float|string|DateTimeInterface $high,
    ): BooleanType {
        throw new LogicException('JSON values have no order: compare ->number() or ->string().');
    }

    /** @param AbstractType|array<mixed>|int|float|string|bool|DateTimeInterface|\BackedEnum $value */
    protected function operand(AbstractType|array|int|float|string|bool|DateTimeInterface|\BackedEnum $value): Expression
    {
        return match (true) {
            $value instanceof self => $value->expression,
            $value instanceof AbstractType => throw new InvalidArgumentException(
                'A JSON value is compared with JSON: ->json() reads text as JSON, Sql::json() makes it of a PHP value.',
            ),
            $value instanceof DateTimeInterface => throw new InvalidArgumentException('JSON has no dates: compare ->string().'),
            default => Sql::json($value instanceof \BackedEnum ? $value->value : $value)->expression,
        };
    }
}
