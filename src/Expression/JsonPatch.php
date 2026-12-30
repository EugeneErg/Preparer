<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\ArrayValue;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\Registry;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\ArrayType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Type\TimeType;
use InvalidArgumentException;

/**
 * JSON with some of its members and elements set, the others as they were: ->merge(['to' => ['zip' => '5'], 'items' => [2 => ['price' => 7]]])
 * and SET data.to.zip = '5', data.items[2].price = 7. What is set is a list of paths; those that start alike are one tree.
 *
 * @internal
 *
 * A tree is a list of keys, each with an Expression or a tree under it.
 *
 * @phpstan-type Tree list<array{Expression, mixed}>
 */
final class JsonPatch
{
    /** @var list<Tree> set one after another: two paths of one list may be one place, items[1] and items[o.n] */
    private array $passes = [];

    /** @var list<list<string>> */
    private array $paths = [];

    private readonly ?ColumnType $type;

    /** @param bool $described only what is described may be set: a string of SQL, as when it is read */
    public function __construct(private readonly Expression $json, private readonly bool $described = false)
    {
        $this->type = JsonMembers::type($json);
    }

    /**
     * Some members of the JSON, as they would be written into it: what is looked for in it.
     *
     * @param array<mixed> $values
     */
    public function some(array $values): Expression
    {
        return $this->whole($this->type, $values, []);
    }

    /** @param array<mixed> $values the members of the JSON, one inside another */
    public function merge(array $values): self
    {
        $this->walk([], $this->type, $values);

        return $this;
    }

    /** @param non-empty-list<Expression> $path */
    public function set(array $path, AbstractType $value): self
    {
        $type = $this->type;

        foreach ($path as $i => $key) {
            $type = $this->under($type, $key, array_slice($path, 0, $i));
        }

        $this->add($path, $this->value($type, $value, $path));

        return $this;
    }

    public function expression(): Expression
    {
        $json = $this->json;

        foreach ($this->passes as $tree) {
            $arguments = [$json];
            $shape = self::shape($tree, $arguments);
            $json = new Call(Func::JsonSet, SqlType::Json, json_encode($shape, JSON_THROW_ON_ERROR), ...$arguments);
        }

        return $json;
    }

    /**
     * @param Tree $tree
     * @param list<Expression> $arguments
     * @return list<array{int, mixed}>
     */
    private static function shape(array $tree, array &$arguments): array
    {
        $shape = [];

        foreach ($tree as [$key, $under]) {
            $arguments[] = $key;
            $at = count($arguments) - 1;

            if ($under instanceof Expression) {
                $arguments[] = $under;
                $shape[] = [$at, count($arguments) - 1];
            } else {
                /** @var Tree $under */
                $shape[] = [$at, self::shape($under, $arguments)];
            }
        }

        return $shape;
    }

    /**
     * @param list<Expression> $path
     * @param array<mixed> $values
     */
    private function walk(array $path, ?ColumnType $type, array $values): void
    {
        foreach ($values as $name => $value) {
            $key = $this->key($name, $type, $path);
            $under = $this->under($type, $key, $path);
            $to = [...$path, $key];

            if (is_array($value) && $this->goesInto($under, $value, $to)) {
                $this->walk($to, $under, $value);
            } else {
                $this->add($to, $this->value($under, $value, $to));
            }
        }
    }

    /**
     * Whether the array names what is set inside, or is itself a list to write.
     *
     * @param array<mixed> $value
     * @param list<Expression> $path
     */
    private function goesInto(?ColumnType $type, array $value, array $path): bool
    {
        return match (true) {
            self::isJson($type) && $type?->members !== [] && $type !== null => true,
            $type?->kind === TypeKind::Array => !array_is_list($value),
            !self::isJson($type) => throw new InvalidArgumentException(sprintf('%s is not JSON inside: a value of its type is wanted, an array is given.', self::name($path))),
            $value === [] => throw new InvalidArgumentException(sprintf('What the empty array of %s is, is not said: an empty list, Sql::json([]), or an empty object, Sql::jsonObject([]).', self::name($path))),
            default => !array_is_list($value),
        };
    }

    /** @param list<Expression> $path */
    private function key(int|string $name, ?ColumnType $type, array $path): Expression
    {
        $object = is_string($name) ? Registry::whole($name) : null;

        if ($object !== null) {
            return $object instanceof AbstractType ? $object->expression : throw new InvalidArgumentException('A key is a name, the number of an element, or an expression.');
        }

        return match (true) {
            $type?->kind === TypeKind::Array => new Literal(is_int($name) ? $name : throw new InvalidArgumentException(sprintf('%s is a list: its elements are named by numbers, from 1, not "%s".', self::name($path), $name)), SqlType::Integer),
            is_int($name) && ($type === null || $type->members === []) => throw new InvalidArgumentException(sprintf(
                'The key %d in %s: a list or an object is there, is not said. Describe it, Column::json([…]); a list as a whole is Sql::json([…]).',
                $name,
                self::name($path),
            )),
            default => new Literal((string) $name, SqlType::String),
        };
    }

    /**
     * What is under the key: its type, null — not described.
     *
     * @param list<Expression> $path
     */
    private function under(?ColumnType $type, Expression $key, array $path): ?ColumnType
    {
        $number = match ($key->sqlType()) {
            SqlType::Integer => true,
            SqlType::String => false,
            default => throw new InvalidArgumentException('A key is a text, the number of an element is a whole number: Sql::param(\'n\', SqlType::Integer), ->toInteger().'),
        };

        if ($number && $key instanceof Literal && $key->value < 1) {
            throw new InvalidArgumentException(sprintf('The elements of %s are counted from 1.', self::name($path)));
        }

        if ($type?->kind === TypeKind::Array) {
            return $number ? $type->element : throw new InvalidArgumentException(sprintf('%s is a list: which element, is said by its number.', self::name($path)));
        }

        if (!self::isJson($type)) {
            throw new InvalidArgumentException(sprintf('%s is not JSON: nothing is set inside it.', self::name($path)));
        }

        if ($type === null || $type->members === []) {
            return $this->described ? throw new InvalidArgumentException(sprintf(
                'What %s holds is not described: Column::json([…]) in the table, or data = data || CAST(\'{"…": …}\' AS json).',
                self::name($path),
            )) : null;
        }

        if ($number) {
            throw new InvalidArgumentException(sprintf('%s is an object: its members have names, not numbers.', self::name($path)));
        }

        return !$key instanceof Literal ? null : $type->members[(string) $key->value] ?? throw new InvalidArgumentException(sprintf(
            '%s has no member "%s" described, only %s.',
            self::name($path),
            $key->value,
            implode(', ', array_keys($type->members)),
        ));
    }

    /**
     * The value as it is written into JSON, so that it is read back as one of the type.
     *
     * @param list<Expression> $path
     */
    private function value(?ColumnType $type, mixed $value, array $path): Expression
    {
        $value = $value instanceof \BackedEnum ? $value->value : $value;
        $expression = match (true) {
            $value instanceof AbstractType => $value->expression,
            $value === null => new Literal(null),
            default => null,
        };

        if ($expression instanceof DefaultValue) {
            throw new InvalidArgumentException('DEFAULT is of a column, not of a member of JSON.');
        }

        if ($expression !== null && ($expression instanceof Literal && $expression->value === null || $value instanceof JsonType)) {
            return $expression;
        }

        if ($type === null || self::isJson($type)) {
            return match (true) {
                $value instanceof ArrayType => $value->toJson()->expression,
                $expression !== null && ($type === null || $type->members === []) => $expression,
                $expression !== null || !is_array($value) && $type !== null && $type->members !== [] => throw $this->wrong($path, 'an object', $value),
                is_array($value) => $this->whole($type, $value, $path),
                default => AbstractType::ofValue($value)->expression,
            };
        }

        if ($type->kind === TypeKind::Array && $type->element !== null) {
            return match (true) {
                $value instanceof ArrayType => self::retyped($value, new ArrayOf($type->element)),
                is_array($value) && array_is_list($value) => $this->list($type->element, $value, $path),
                default => throw $this->wrong($path, 'a list', $value),
            };
        }

        $from = $expression === null ? null : $expression->sqlType();
        $to = $type->sqlType();
        $numbers = [SqlType::Integer, SqlType::Numeric, SqlType::Float];
        $given = $expression instanceof Literal ? $expression->value : $value;

        // a parameter without a type takes the member's
        if ($expression instanceof Param && $from === SqlType::Unknown) {
            [$expression, $from] = [new Param($expression->name, $to), $to];
        }

        if ($to === SqlType::Time && $value instanceof \DateTimeInterface) {
            $value = $given = TimeType::text($value->format('H:i:s.u'));
        }

        $fits = match (true) {
            $value instanceof \DateTimeInterface => $to === SqlType::DateTime,
            $value instanceof \DateInterval => in_array($to, [SqlType::Months, SqlType::Duration, SqlType::Interval], true),
            is_int($given) && ($from === null || $from === SqlType::Integer) => in_array($to, $numbers, true),
            is_float($given) => in_array($to, [SqlType::Numeric, SqlType::Float], true),
            is_bool($given) => $to === SqlType::Boolean,
            // as in a column: '4.80' is a decimal, '2026-01-02' a date
            is_string($given) && ($from === null || $from === SqlType::String) => $to === SqlType::String && ($type->kind !== TypeKind::Enum || in_array($given, $type->values, true))
                || in_array($to, [SqlType::DateTime, SqlType::Time], true) || in_array($to, [SqlType::Numeric, SqlType::Float], true) && is_numeric($given),
            $from !== null => $from === $to || $to !== SqlType::Integer && in_array($from, $numbers, true) && in_array($to, $numbers, true),
            default => false,
        };

        if (!$fits) {
            throw $this->wrong($path, $type->kind === TypeKind::Enum ? 'one of ' . implode(', ', $type->values) : $to->value, $value);
        }

        // what JSON writes itself: a number, a text, true and false
        if (in_array($type->kind, [TypeKind::Integer, TypeKind::Boolean, TypeKind::String, TypeKind::Enum], true)) {
            return $expression ?? new Literal($given, $to);
        }

        // the rest as an element of an array of the type is written
        $of = new ArrayOf($type);

        return (new ArrayType(ArrayValue::ofList([$expression ?? $value], $of)->retyped($of)))->toJson()->get(0)->expression;
    }

    /**
     * A list written whole.
     *
     * @param list<mixed> $values
     * @param list<Expression> $path
     */
    private function list(ColumnType $element, array $values, array $path): Expression
    {
        if ($values === []) {
            return Sql::json([])->expression;
        }

        if (self::isJson($element) || $element->kind === TypeKind::Array || array_filter($values, static fn (mixed $v): bool => $v instanceof AbstractType) !== []) {
            return Sql::jsonArray(array_map(
                fn (mixed $value, int $i): AbstractType => AbstractType::of($this->value($element, $value, [...$path, new Literal($i + 1)])),
                $values,
                array_keys($values),
            ), nulls: true)->expression;
        }

        $of = new ArrayOf($element);

        return (new ArrayType(ArrayValue::ofList($values, $of)->retyped($of)))->toJson()->expression;
    }

    /**
     * An object, or JSON not described, written whole.
     *
     * @param array<mixed> $values
     * @param list<Expression> $path
     */
    private function whole(?ColumnType $type, array $values, array $path): Expression
    {
        if (array_is_list($values) && ($type === null || $type->members === [])) {
            return $this->list(ColumnType::json(), $values, $path);
        }

        $members = [];

        foreach ($values as $name => $value) {
            $key = new Literal((string) $name, SqlType::String);
            $members[(string) $name] = AbstractType::of($this->value($this->under($type, $key, $path), $value, [...$path, $key]));
        }

        return Sql::jsonObject($members)->expression;
    }

    /** @param ArrayType<AbstractType> $array */
    private static function retyped(ArrayType $array, ArrayOf $of): Expression
    {
        return ($array->expression instanceof ArrayValue ? new ArrayType($array->expression->retyped($of)) : $array)->toJson()->expression;
    }

    /**
     * @param non-empty-list<Expression> $path
     */
    private function add(array $path, Expression $value): void
    {
        $names = array_map(static fn (Expression $key): string => $key->sqlType()->value . ' ' . $key->identity(), $path);

        foreach ($this->paths as $other) {
            $common = min(count($names), count($other));

            if (array_slice($names, 0, $common) === array_slice($other, 0, $common)) {
                throw new InvalidArgumentException(sprintf('%s is given twice, or what is inside it.', self::name(array_slice($path, 0, $common))));
            }
        }

        $this->paths[] = $names;
        $last = array_key_last($this->passes);

        if ($last === null || !self::put($this->passes[$last], $path, $value)) {
            $tree = [];
            self::put($tree, $path, $value);
            $this->passes[] = $tree;
        }
    }

    /**
     * @param Tree $tree
     * @param non-empty-list<Expression> $path
     * @return bool false — it may be one place with what is there already
     */
    private static function put(array &$tree, array $path, Expression $value): bool
    {
        $key = array_shift($path);

        foreach ($tree as $i => [$other]) {
            if ($other->identity() === $key->identity() && $path !== []) {
                return self::put($tree[$i][1], $path, $value);
            }
        }

        if ($tree !== [] && !($key instanceof Literal && $tree[0][0] instanceof Literal)) {
            return false;
        }

        if ($path !== []) {
            $under = [];
            self::put($under, $path, $value);
            $value = $under;
        }

        $tree[] = [$key, $value];

        return true;
    }

    private static function isJson(?ColumnType $type): bool
    {
        return $type === null || $type->kind === TypeKind::Json;
    }

    /** @param list<Expression> $path */
    private function wrong(array $path, string $wanted, mixed $value): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('%s is %s, %s is given.', self::name($path), $wanted, match (true) {
            $value instanceof AbstractType => $value->expression->sqlType()->value,
            is_array($value) => 'an array',
            default => get_debug_type($value),
        }));
    }

    /** @param list<Expression> $path */
    private static function name(array $path): string
    {
        $name = '';

        foreach ($path as $key) {
            $text = $key instanceof Literal ? (string) $key->value : '…';
            $name .= $key->sqlType() === SqlType::Integer ? "[$text]" : ($name === '' ? '' : '.') . $text;
        }

        return $name === '' ? 'The JSON' : '"' . $name . '"';
    }
}
