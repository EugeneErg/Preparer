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
 *         'phone' => Index::on('phone', 'created'),                             // users_phone_idx
 *         'email' => Index::on(fn (Table $t) => $t->email->lower())->unique(),
 *         'last' => Index::on(fn (Table $t) => new Order($t->created->expression, true)),
 *         'user' => Index::on('user_id')->include('total'),
 *         'tags' => Index::on('tags')->gin(),                                   // has(), contains() of an array
 *         'bio' => Index::on('bio')->fulltext(),
 *         'ix_old' => Index::on('fax')->exact(),                                // ix_old
 *     ])
 *
 * In AlterTable besides: ->change() — another under the same name, Index::rename('…'), Index::drop().
 * For CONCURRENTLY there is CreateIndex: it is a statement by itself.
 */
final readonly class Index
{
    /**
     * @param list<string|Closure> $parts
     * @param (Closure(Table): BooleanType)|null $where
     * @param (Closure(string, Table): CreateIndex)|null $made by the string syntax
     */
    private function __construct(
        private array $parts,
        private bool $unique = false,
        private bool|string $fulltext = false,
        private bool $spatial = false,
        private ?Closure $where = null,
        private ?Closure $made = null,
        /** The key is the name in the database. */
        public bool $exact = false,
        private bool $nullsEqual = false,
        /** @var list<string> */
        private array $include = [],
        private bool $gin = false,
    ) {
    }

    /** Of columns, by their names, or of expressions: fn (Table $t) => $t->email->lower(). */
    public static function on(string|Closure $part, string|Closure ...$more): self
    {
        return new self([$part, ...array_values($more)]);
    }

    /**
     * No two rows of the same values.
     *
     * @param bool $nullsEqual a row with NULL there is one, as with any other value (NULLS NOT DISTINCT, PostgreSQL 15); NULLs differ otherwise
     */
    public function unique(bool $nullsEqual = false): self
    {
        return $this->with(unique: true, nullsEqual: $nullsEqual);
    }

    /** For search in the texts of its columns as in one (docs/search.md); of a language: PostgreSQL's. */
    public function fulltext(string $language = 'simple'): self
    {
        return $this->with(fulltext: $language === 'simple' ?: $language);
    }

    /**
     * Columns kept in the index beside its own: a query of these alone does not go to the table for them. No order and no
     * uniqueness of theirs. In MySQL they stand last in the index, which does the same; of a unique one — E15.
     */
    public function include(string $column, string ...$more): self
    {
        return $this->with(include: [$column, ...array_values($more)]);
    }

    /**
     * For search by what is inside: an array — has(), contains(), overlaps(); JSON — contains() (docs/ddl.md). In MySQL of one
     * array of whole numbers or of strings of a known length, and such a column takes no NULL inside its arrays.
     */
    public function gin(): self
    {
        return $this->with(gin: true);
    }

    /** For figures, of one column (docs/geometry.md). */
    public function spatial(): self
    {
        return $this->with(spatial: true);
    }

    /**
     * Of the rows the condition holds for: PostgreSQL's, E15 in MySQL.
     *
     * @param Closure(Table): BooleanType $condition
     */
    public function where(Closure $condition): self
    {
        return $this->with(where: $condition);
    }

    /** The key is its name in the database, letter for letter: for an index named otherwise than ours. */
    public function exact(): self
    {
        return $this->with(exact: true);
    }

    /** In AlterTable: the index of that name is dropped, this one made. */
    public function change(): IndexChange
    {
        return new IndexChange($this, exact: $this->exact);
    }

    /**
     * In AlterTable: the index gets that key, 'tel' => Index::rename('phone') makes users_tel_idx users_phone_idx.
     *
     * @param bool $exact $name is the new name in the database as it is; of the old one it is ->exact()
     */
    public static function rename(string $name, bool $exact = false): IndexChange
    {
        return new IndexChange(newName: $name, exactNew: $exact);
    }

    /** In AlterTable: the index goes. */
    public static function drop(): IndexDrop
    {
        return new IndexDrop();
    }

    /** @internal the name in the database */
    public static function nameOf(string $table, string $key, bool $exact): string
    {
        $name = $exact ? $key : $table . '_' . $key . '_idx';

        // PostgreSQL would cut it and say nothing, and two that are cut may be one
        return strlen($name) <= 63 ? $name : throw new InvalidArgumentException(sprintf('The name of the index "%s" is longer than 63 bytes: give it a shorter key, or a name of its own, ->exact().', $name));
    }

    /**
     * @internal the string syntax has its own; there a name is as written
     * @param Closure(string, Table): CreateIndex $make
     */
    public static function made(Closure $make): self
    {
        return new self([], made: $make, exact: true);
    }

    /** @internal */
    public function of(string $name, Table $table): CreateIndex
    {
        if ($this->made !== null) {
            return ($this->made)($name, $table);
        }

        $parts = array_map(static function (string|Closure $part) use ($table): AbstractType|Order {
            $value = is_string($part) ? $table->__get($part) : $part($table);

            return $value instanceof AbstractType || $value instanceof Order ? $value : throw new InvalidArgumentException('A part of an index is a column or a value of columns: fn (Table $t) => $t->email->lower().');
        }, $this->parts);

        return new CreateIndex(
            $name,
            $table,
            $parts !== [] ? $parts : throw new InvalidArgumentException('An index is of something: Index::on(\'email\').'),
            $this->unique,
            where: $this->where === null ? null : ($this->where)($table),
            fulltext: $this->fulltext,
            spatial: $this->spatial,
            nullsEqual: $this->nullsEqual,
            include: $this->include,
            gin: $this->gin,
        );
    }

    /** @param list<string>|null $include */
    private function with(?bool $unique = null, bool|string|null $fulltext = null, ?bool $spatial = null, ?Closure $where = null, ?bool $exact = null, ?bool $nullsEqual = null, ?array $include = null, ?bool $gin = null): self
    {
        return new self(
            $this->parts,
            $unique ?? $this->unique,
            $fulltext ?? $this->fulltext,
            $spatial ?? $this->spatial,
            $where ?? $this->where,
            $this->made,
            $exact ?? $this->exact,
            $nullsEqual ?? $this->nullsEqual,
            $include ?? $this->include,
            $gin ?? $this->gin,
        );
    }
}
