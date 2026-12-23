<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use Closure;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * An index of a table. Its key in the array is its name among those of the table; in the database it is <table>_<key>_idx,
 * as one schema of PostgreSQL has no two indexes of one name (docs/ddl.md):
 *
 *     new Table('users', columns: […], indexes: [
 *         'phone' => Index::on('phone', 'created'),                   // users_phone_idx
 *         'email' => Index::unique(fn (Table $t) => $t->email->lower()),
 *         'ix_old' => Index::exact()->on('bio'),                      // ix_old
 *         'last' => Index::on(fn (Table $t) => new Order($t->created->expression, true)),
 *     ])
 *
 * In AlterTable besides: ->change() — another under the same name, Index::rename('…'), Index::drop().
 * For CONCURRENTLY there is CreateIndex: it is a statement by itself.
 */
final readonly class Index
{
    /** @param Closure(string, Table): CreateIndex $make */
    private function __construct(private Closure $make, public bool $exact = false)
    {
    }

    /** Of columns, by their names, or of expressions: fn (Table $t) => $t->email->lower(). */
    public static function on(string|Closure ...$parts): self
    {
        return new self(static fn (string $name, Table $table): CreateIndex => new CreateIndex($name, $table, self::parts($parts, $table)));
    }

    /** No two rows of the same values. */
    public static function unique(string|Closure ...$parts): self
    {
        return new self(static fn (string $name, Table $table): CreateIndex => new CreateIndex($name, $table, self::parts($parts, $table), unique: true));
    }

    /**
     * For search in the texts of these columns as in one (docs/search.md); of a language: PostgreSQL's.
     *
     * @param string|list<string> $columns
     */
    public static function fulltext(string|array $columns, string $language = 'simple'): self
    {
        return new self(static fn (string $name, Table $table): CreateIndex => new CreateIndex($name, $table, self::parts((array) $columns, $table), fulltext: $language === 'simple' ?: $language));
    }

    /** For figures (docs/geometry.md). */
    public static function spatial(string $column): self
    {
        return new self(static fn (string $name, Table $table): CreateIndex => new CreateIndex($name, $table, self::parts([$column], $table), spatial: true));
    }

    /**
     * Of the rows the condition holds for: PostgreSQL's, E15 in MySQL.
     *
     * @param Closure(Table): BooleanType $condition
     */
    public function where(Closure $condition): self
    {
        $make = $this->make;

        return new self(static function (string $name, Table $table) use ($make, $condition): CreateIndex {
            $index = $make($name, $table);

            return new CreateIndex($index->name, $index->table, $index->parts, $index->unique, $index->ifNotExists, $condition($table), $index->fulltext, $index->spatial);
        }, $this->exact);
    }

    /** In AlterTable: the index of that name is dropped, this one made. */
    public function change(): IndexChange
    {
        return new IndexChange($this, exact: $this->exact);
    }

    public static function rename(string $name): IndexChange
    {
        return new IndexChange(newName: $name);
    }

    public static function drop(): IndexDrop
    {
        return new IndexDrop();
    }

    /** The key is the name in the database: for an index named otherwise than ours. */
    public static function exact(): ExactIndex
    {
        return new ExactIndex();
    }

    /** @internal */
    public function exactly(): self
    {
        return new self($this->make, true);
    }

    /**
     * @internal the name in the database
     */
    public static function nameOf(string $table, string $key, bool $exact): string
    {
        $name = $exact ? $key : $table . '_' . $key . '_idx';

        // PostgreSQL would cut it and say nothing, and two that are cut may be one
        return strlen($name) <= 63 ? $name : throw new InvalidArgumentException(sprintf('The name of the index "%s" is longer than 63 bytes: give it a shorter key, or a name of its own, Index::exact().', $name));
    }

    /**
     * @internal the string syntax has its own
     * @param Closure(string, Table): CreateIndex $make
     */
    public static function made(Closure $make): self
    {
        return new self($make, true); // SQL: a name is as written
    }

    /** @internal */
    public function of(string $name, Table $table): CreateIndex
    {
        return ($this->make)($name, $table);
    }

    /**
     * @param array<string|Closure> $parts
     * @return non-empty-list<AbstractType|Order>
     */
    private static function parts(array $parts, Table $table): array
    {
        $values = array_map(static function (string|Closure $part) use ($table): AbstractType|Order {
            $value = is_string($part) ? $table->__get($part) : $part($table);

            return $value instanceof AbstractType || $value instanceof Order ? $value : throw new InvalidArgumentException('A part of an index is a column or a value of columns: fn (Table $t) => $t->email->lower().');
        }, array_values($parts));

        return $values !== [] ? $values : throw new InvalidArgumentException('An index is of something: Index::on(\'email\').');
    }
}
