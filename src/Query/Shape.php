<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * How a row looks to who has asked for it: the database gives columns, and some of them are put into arrays inside it,
 * ['id' => $o->id, 'user' => ['name' => $u->name]] (docs/nested.md).
 *
 * @internal
 *
 * @phpstan-type Tree array<array-key, mixed>
 */
final readonly class Shape
{
    /** PostgreSQL cuts a longer name off. */
    private const LONGEST = 60;

    /**
     * @param array<string, AbstractType> $values the columns of the database, by their names there
     * @param Tree $tree key => the name of a column, or a tree under the key
     */
    private function __construct(public array $values, private array $tree, public bool $isFlat)
    {
    }

    /** @param array<array-key, mixed> $given key => a value, or an array of them */
    public static function of(array $given): self
    {
        $values = [];
        $isFlat = true;
        $tree = self::tree($given, [], $given, $values, $isFlat);

        return new self($values, $tree, $isFlat);
    }

    /** The same with one value more, under a name of its own. */
    public function also(string $name, AbstractType $value): self
    {
        if (isset($this->values[$name]) || array_key_exists($name, $this->tree)) {
            throw new InvalidArgumentException(sprintf('"%s" is in the list twice.', $name));
        }

        return new self([...$this->values, $name => $value], [...$this->tree, $name => $name], $this->isFlat);
    }

    /**
     * @param array<string, mixed> $row by the names of the columns
     *
     * @return array<string, mixed>
     */
    public function put(array $row): array
    {
        /** @var array<string, mixed> */
        return self::filled($this->tree, $row);
    }

    /**
     * @param array<array-key, mixed> $given
     * @param list<string> $path
     * @param array<array-key, mixed> $own the list itself: its keys are names already
     * @param array<string, AbstractType> $values
     *
     * @return Tree
     */
    private static function tree(array $given, array $path, array $own, array &$values, bool &$isFlat): array
    {
        $tree = [];

        foreach ($given as $key => $value) {
            $way = [...$path, (string) $key];

            if (is_array($value)) {
                $isFlat = false;
                $tree[$key] = $value !== [] ? self::tree($value, $way, $own, $values, $isFlat) : throw new InvalidArgumentException(sprintf('"%s" of the list is an array of nothing.', implode('.', $way)));

                continue;
            }

            if (!$value instanceof AbstractType) {
                throw new InvalidArgumentException(sprintf('"%s" of the list is %s, not a value: a column, an aggregate, Sql::value(1).', implode('.', $way), get_debug_type($value)));
            }

            $name = implode('.', $way);

            // a key of its own may be "user.name" too
            for ($i = 1; $path !== [] && (strlen($name) > self::LONGEST || isset($values[$name]) || array_key_exists($name, $own)); $i++) {
                $name = 'c' . (count($values) + $i);
            }

            if (isset($values[$name])) {
                throw new InvalidArgumentException(sprintf('"%s" is in the list twice.', $name));
            }

            $values[$name] = $value;
            $tree[$key] = $name;
        }

        return $tree;
    }

    /**
     * @param Tree $tree
     * @param array<string, mixed> $row
     *
     * @return Tree
     */
    private static function filled(array $tree, array $row): array
    {
        foreach ($tree as $key => $under) {
            $tree[$key] = is_array($under) ? self::filled($under, $row) : $row[$under] ?? null;
        }

        return $tree;
    }
}
