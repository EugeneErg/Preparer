<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Schema\PartitionKind;
use EugeneErg\Preparer\Schema\Partitioning;
use EugeneErg\Preparer\Schema\Partition;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Schema\Index;
use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Excluded;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Old;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Routine\Row;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * A table: a source for queries and, with columns, a schema for CREATE TABLE.
 *
 *     $users = new Table('users', columns: [
 *         'id' => Column::bigInt()->identity()->primaryKey(),
 *         'email' => Column::varchar(255)->notNull()->unique(),
 *     ]);
 *     $users->email;                       // StringType, typed by the schema
 *
 * Without columns it is just a name: $users->email is then of unknown type; column('email', Column::text()) says it,
 * and getString('email') for short.
 * PHPStan knows the columns from the array given (extension.neon): $users->email is StringType there too,
 * and $users->emial an error. (The properties of the class itself have names no column is likely to have.)
 *
 * @template TColumns of array<string, Column<AbstractType>> = array<string, Column<AbstractType>>
 */
final class Table implements Source
{
    use HasFields;
    use Embeddable;

    /** @var TColumns */
    private array $tableColumns;

    /** @var list<Constraint> */
    private array $tableConstraints = [];

    private readonly string $tableName;

    private readonly ?string $tableSchema;

    /** @var array<string, Index> */
    private readonly array $tableIndexes;

    private ?Sample $tableSample = null;

    private ?string $tableComment = null;

    private ?Partitioning $tablePartitioning = null;

    /** @var array{of: Table, there: bool, never: ?string}|null of the rows a statement has changed */
    private ?array $tableChanged = null;

    /**
     * @param TColumns $columns
     * @param array<string, Index> $indexes by their names; made with the table
     */
    public function __construct(string $name, ?string $schema = null, array $columns = [], array $indexes = [])
    {
        $this->tableIndexes = $indexes;
        $this->tableName = $name;
        $this->tableSchema = $schema;

        foreach ($columns as $column => $definition) {
            if ($definition->type->kind === TypeKind::Array && (new ArrayOf($definition->type))->leaf()->kind === TypeKind::Json) {
                throw new InvalidArgumentException(sprintf('"%s": an array of JSON is JSON itself, Column::json(); its elements are read by ->asArray(Column::json([…])).', $column));
            }

            if (($wrong = $definition->notDeferrable()) !== null) {
                throw new InvalidArgumentException(sprintf('"%s": %s', $column, $wrong));
            }

            $type = $this->ownType((string) $column, $definition->type);

            if ($type !== $definition->type) {
                $columns[$column] = $definition->withType($type);
            }
        }

        /** @var TColumns $columns */
        $columns = self::inOrder($columns);
        $this->tableColumns = $columns;
    }

    /**
     * Those that say their place, after('email') or first(), put there one by one; the others stand as given.
     *
     * @param array<string, Column<AbstractType>> $columns
     * @return array<string, Column<AbstractType>>
     */
    private static function inOrder(array $columns): array
    {
        $placed = array_filter($columns, static fn (Column $c): bool => $c->first || $c->after !== null);

        if ($placed === []) {
            return $columns;
        }

        $names = array_map('strval', array_keys(array_diff_key($columns, $placed)));

        while ($placed !== []) {
            $left = count($placed);

            foreach ($placed as $name => $column) {
                $at = $column->first ? 0 : array_search($column->after, $names, true);

                if ($at !== false) {
                    array_splice($names, $column->first ? 0 : $at + 1, 0, [(string) $name]);
                    unset($placed[$name]);
                }
            }

            if (count($placed) === $left) {
                $name = array_key_first($placed);

                throw new InvalidArgumentException(sprintf('"%s" stands after "%s", which %s.', $name, $placed[$name]->after, isset($columns[$placed[$name]->after]) ? 'stands after it itself' : 'the table does not have'));
            }
        }

        $ordered = [];

        foreach ($names as $name) {
            $ordered[$name] = $columns[$name]->placed();
        }

        return $ordered;
    }

    public function getName(): string
    {
        return $this->tableName;
    }

    public function getSchema(): ?string
    {
        return $this->tableSchema;
    }

    /** @return TColumns */
    public function getColumns(): array
    {
        return $this->tableColumns;
    }

    /** @return array<string, Index> the indexes given here; those of the database: $db->schema()->indexes('users') */
    public function getIndexes(): array
    {
        return $this->tableIndexes;
    }

    /**
     * What the table is, kept in the database beside it; an empty text is none. Of a table that is there already it is
     * changed by new AlterTable($table, comment: '…').
     *
     * @return $this
     */
    public function comment(string $text): self
    {
        $this->tableComment = $text === '' ? null : $text;

        return $this;
    }

    /**
     * Laid in parts, each of its own range of a column: rows of an old year go at once, with their partition
     * (docs/partitions.md).
     *
     *     $events->partitionByRange('at', ['y2025' => Range::of('2025-01-01', '2026-01-01'), 'y2026' => Range::of('2026-01-01', null)]);
     *
     * @param non-empty-array<string, Range|Partition> $partitions by their names, [from, to)
     * @return $this
     */
    public function partitionByRange(string $column, array $partitions): self
    {
        $this->tablePartitioning = new Partitioning(PartitionKind::Range, $column, $partitions);

        return $this;
    }

    /**
     * @param non-empty-array<string, Partition|list<int|string|bool|\DateTimeInterface|null>> $partitions by their names, the values of each
     * @return $this
     */
    public function partitionByList(string $column, array $partitions): self
    {
        $this->tablePartitioning = new Partitioning(PartitionKind::List, $column, $partitions);

        return $this;
    }

    /**
     * Rows laid evenly, by nothing in particular.
     *
     * @return $this
     */
    public function partitionByHash(string $column, int $partitions): self
    {
        $this->tablePartitioning = new Partitioning(PartitionKind::Hash, $column, [], $partitions);

        return $this;
    }

    /**
     * @internal the rows a statement has changed, that its trigger reads as a table (docs/triggers.md)
     * @param bool $there false — no rows at this change
     * @param string|null $never why they may not be read at all
     * @return self<TColumns>
     */
    public function changed(string $name, bool $there, ?string $never): self
    {
        $rows = new self($name, columns: $this->tableColumns);
        $rows->tableChanged = ['of' => $this, 'there' => $there, 'never' => $never];

        return $rows;
    }

    /**
     * @internal
     * @return array{of: Table, there: bool, never: ?string}|null
     */
    public function getChanged(): ?array
    {
        return $this->tableChanged;
    }

    /** @internal as the database has it */
    public function laid(?Partitioning $partitioning): self
    {
        $this->tablePartitioning = $partitioning;

        return $this;
    }

    public function getPartitioning(): ?Partitioning
    {
        return $this->tablePartitioning;
    }

    public function getComment(): ?string
    {
        return $this->tableComment;
    }

    /** @return list<Constraint> table constraints added with primaryKey(), unique(), foreignKey(), check() */
    public function getConstraints(): array
    {
        return $this->tableConstraints;
    }

    /** A column by its name, typed by the schema; of unknown type without one. */
    public function __get(string $column): AbstractType
    {
        if ($this->tableColumns === []) {
            return AbstractType::of(new Field($this, $column, SqlType::Unknown));
        }

        $definition = $this->tableColumns[$column]
            ?? throw new InvalidArgumentException(sprintf('Table "%s" has no column "%s".', $this->tableName, $column));

        return AbstractType::of(new Field($this, $column, $definition->type->sqlType()));
    }

    /**
     * A column of a table that is not described, its type said here: the same Column the table would be made with.
     *
     *     $places = new Table('places');
     *     $places->column('at', Column::point())->x()
     *     Sql::select("SELECT ST_X({$places->column('at', Column::point())}) FROM {$places}")
     *
     * The type is taken at its word: if the column of the database is another, the database says so. Only the type
     * counts here; NOT NULL, keys and defaults do not. A described table knows its columns itself: a type other
     * than the described one is an error — except for a type the library does not know, read from the database, and for
     * geometry of any figures, said more exactly: $places->column('shape', Column::geometry('Point', 4326, Dimension::XYZ))->z().
     *
     * @template T of AbstractType
     * @param Column<T> $type
     * @return T
     */
    public function column(string $name, Column $type): AbstractType
    {
        $own = $this->typeOf($name, $type->type);

        /** @var T */
        return AbstractType::of(new Field($this, $name, $own->sqlType(), named: $own));
    }

    /**
     * The type of a column, said by hand: as this table keeps it; an error if the table is described otherwise.
     *
     * @internal
     */
    public function typeOf(string $name, ColumnType $type): ColumnType
    {
        $this->field($name, SqlType::Unknown); // a described table has the column
        $own = $this->ownType($name, $type);
        $described = ($this->tableColumns[$name] ?? null)?->type;

        // geometry of any figures, said more exactly: a point, in this SRID, with a height
        if ($described !== null && $described->kind === TypeKind::Geometry && $own->kind === TypeKind::Geometry
            && in_array($described->shape, [null, $own->shape], true) && in_array($described->srid, [null, $own->srid], true)
            && in_array($described->dimension, [Dimension::Any, $own->dimension], true)) {
            return ColumnType::geometry($own->shape, $own->srid, $own->dimension, $described->geography);
        }

        // JSON whose members are not said
        if ($described?->kind === TypeKind::Json && $described->members === [] && $own->kind === TypeKind::Json) {
            return ColumnType::json($described->verbatim, $own->members);
        }

        return $described === null || $described->sqlType() === SqlType::Unknown || $described == $own ? $own : throw new InvalidArgumentException(sprintf(
            'The column "%s" of the table "%s" is described with another type: take it as it is, $table->%1$s.',
            $name,
            $this->tableName,
        ));
    }

    public function __isset(string $column): bool
    {
        return $this->tableColumns === [] || isset($this->tableColumns[$column]);
    }

    /**
     * Every described column, for a list: SELECT * — new SelectQuery($users->all(), $users).
     *
     * @return non-empty-array<string, AbstractType>
     */
    public function all(): array
    {
        $all = [];

        foreach (array_keys($this->tableColumns) as $name) {
            $all[(string) $name] = $this->__get((string) $name);
        }

        return $all !== [] ? $all : throw new InvalidArgumentException(sprintf(
            'The table "%1$s" is not described, so its columns are not known: name the columns, or describe it, new Table(\'%1$s\', columns: […]).',
            $this->tableName,
        ));
    }

    /**
     * The unique keys known from the schema: the primary key and every unique one, as column lists.
     *
     * @return list<list<string>>
     */
    public function getKeys(): array
    {
        // one checked later may be of two rows until then
        $keys = [];
        $primary = [];

        foreach ($this->tableColumns as $name => $column) {
            if ($column->deferrable !== null) {
                continue;
            }

            if ($column->primaryKey) {
                $primary[] = (string) $name;
            }

            if ($column->unique) {
                $keys[] = [(string) $name];
            }
        }

        if ($primary !== []) {
            $keys[] = $primary;
        }

        foreach ($this->tableConstraints as $constraint) {
            if ($constraint->deferrable === null && in_array($constraint->kind, [ConstraintKind::PrimaryKey, ConstraintKind::Unique], true)) {
                $keys[] = $constraint->columns;
            }
        }

        return $keys;
    }

    /**
     * A second, independent occurrence of the same table — for self-joins (Р3).
     *
     * @return self<TColumns>
     */
    public function copy(): self
    {
        $copy = new self($this->tableName, $this->tableSchema, $this->tableColumns, $this->tableIndexes);
        $copy->tableConstraints = $this->tableConstraints;
        $copy->tableSample = $this->tableSample;
        $copy->tableComment = $this->tableComment;
        $copy->tablePartitioning = $this->tablePartitioning;
        $copy->tableChanged = $this->tableChanged;

        return $copy;
    }

    /**
     * The row as it was before the change, in what a change returns:
     *
     *     $raise = $rows->update($orders, ['total' => $orders->total->plus(5)]);
     *     $raise->select(['was' => $orders->old()->total, 'now' => $orders->total]);
     *
     * Of a row inserted every column of it is NULL (docs/returning.md).
     *
     * @return Row<TColumns>
     */
    public function old(): Row
    {
        return new Row($this, fn (string $name, ColumnType $type): Old => new Old($this, $name, $type));
    }

    /**
     * The row that was not inserted, in onConflictUpdate(): ['stock' => $products->stock->plus($products->excluded()->stock)].
     *
     * @return Row<TColumns>
     */
    public function excluded(): Row
    {
        return new Row($this, fn (string $name, ColumnType $type): Excluded => new Excluded($this, $name, $type->sqlType()));
    }

    /**
     * A part of the rows, by chance: about $percent of them, TABLESAMPLE of the standard. It is a source of its own:
     *
     *     $some = $orders->sample(10);
     *     (new Rows())->from($some)->select(['average' => $some->total]);
     *
     * $seed gives the same rows again while the table does not change; other ones in another database. With $pages whole
     * pages of the table are taken, SYSTEM: faster, and rows written together come together. MySQL takes rows either way.
     *
     * @return self<TColumns>
     */
    public function sample(int|float|Param|AbstractType $percent, int|Param|AbstractType|null $seed = null, bool $pages = false): self
    {
        if ($this->tableSample !== null) {
            throw new InvalidArgumentException('A sample of a sample: take the percent at once.');
        }

        $sample = $this->copy();
        $sample->tableSample = new Sample(
            is_int($percent) || is_float($percent) ? $percent : Param::given($percent, SqlType::Numeric, 'The percent of a sample'),
            $seed === null || is_int($seed) ? $seed : self::whole(Param::given($seed, SqlType::Integer, 'The seed of a sample')),
            $pages,
        );

        return $sample;
    }

    private static function whole(int|float|Param $seed): int|Param
    {
        return is_float($seed) ? throw new InvalidArgumentException('The seed of a sample is a whole number.') : $seed;
    }

    /** @internal */
    public function getSample(): ?Sample
    {
        return $this->tableSample;
    }

    /** @return $this */
    public function primaryKey(string ...$columns): self
    {
        $this->tableConstraints[] = Constraint::primaryKey(array_values($columns));

        return $this;
    }

    /**
     * @param list<string> $columns
     * @param bool $nullsEqual a row with NULL there is one, as with any other value (NULLS NOT DISTINCT, PostgreSQL 15); NULLs differ otherwise
     * @param bool $deferrable checked at COMMIT; PostgreSQL's (docs/ddl.md)
     * @param string|null $withoutOverlaps a column of a range: rows of the same $columns are there, their ranges do not overlap (docs/ddl.md)
     * @param BooleanType|null $where of withoutOverlaps: only among the rows it holds for
     * @return $this
     */
    public function unique(array $columns, ?string $name = null, bool $nullsEqual = false, bool $deferrable = false, ?string $withoutOverlaps = null, ?BooleanType $where = null): self
    {
        if ($where !== null && $withoutOverlaps === null) {
            throw new InvalidArgumentException('where: is of withoutOverlaps:. Unique among some of the rows is an index: Index::on(…)->unique()->where(…).');
        }

        if ($withoutOverlaps !== null && $nullsEqual) {
            throw new InvalidArgumentException('Rows with NULL never conflict where ranges may not overlap: nullsEqual: is not of it.');
        }

        $constraint = $withoutOverlaps === null ? Constraint::unique($columns, $name, $nullsEqual) : Constraint::withoutOverlaps($columns, $withoutOverlaps, $where, $name);
        $this->tableConstraints[] = $deferrable ? $constraint->deferrable() : $constraint;

        return $this;
    }

    /**
     * @param list<string> $columns
     * @param non-empty-list<AbstractType> $references columns of one other table, in the same order
     * @param bool $deferrable checked at COMMIT; PostgreSQL's (docs/ddl.md)
     * @return $this
     */
    public function foreignKey(
        array $columns,
        array $references,
        ReferenceAction $onDelete = ReferenceAction::NoAction,
        ReferenceAction $onUpdate = ReferenceAction::NoAction,
        ?string $name = null,
        bool $deferrable = false,
    ): self {
        $fields = array_map(static fn (AbstractType $r): Field => $r->expression instanceof Field
            ? $r->expression
            : throw new InvalidArgumentException('A foreign key references columns: $table->column.'), $references);
        $constraint = Constraint::foreignKey($columns, $fields, $onDelete, $onUpdate, $name);
        $this->tableConstraints[] = $deferrable ? $constraint->deferrable() : $constraint;

        return $this;
    }

    /**
     * A CHECK on this table's columns: $users->check($users->balance->greaterOrEquals(0)).
     *
     * @return $this
     */
    public function check(BooleanType $condition, ?string $name = null): self
    {
        $this->tableConstraints[] = Constraint::check($condition->expression, $name);

        return $this;
    }

    /**
     * A constraint built apart (Constraint::…), as the string syntax does.
     *
     * @return $this
     */
    public function addConstraint(Constraint $constraint): self
    {
        $this->tableConstraints[] = $constraint;

        return $this;
    }

    protected function field(string $name, SqlType $type): Field
    {
        if ($this->tableColumns !== [] && !isset($this->tableColumns[$name])) {
            throw new InvalidArgumentException(sprintf('Table "%s" has no column "%s".', $this->tableName, $name));
        }

        return new Field($this, $name, $type);
    }

    /** An enum is its type of the database where there is one (docs/ddl.md, Т1): <table>_<column>, unless read with its own. */
    private function ownType(string $column, ColumnType $type): ColumnType
    {
        $name = $this->tableName . '_' . $column;

        if (in_array($type->kind, [TypeKind::Enum, TypeKind::Set], true) && $type->raw === null && !$type->caseInsensitive) {
            return $type->named($name, $this->tableSchema);
        }

        $element = $type->element;

        // an array of enums: its elements' type is the column's
        return $type->kind === TypeKind::Array && $element !== null && $element->kind === TypeKind::Enum && $element->raw === null
            ? ColumnType::array($element->named($name, $this->tableSchema), $type->length)
            : $type;
    }
}
