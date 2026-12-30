<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use EugeneErg\Preparer\Type\MixedType;
use EugeneErg\Preparer\Enum\Deferrable;
use DateTimeInterface;
use EugeneErg\Preparer\Ddl\ColumnChange;
use EugeneErg\Preparer\Ddl\ColumnDrop;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\TypedValue;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Type\MonthsType;
use EugeneErg\Preparer\Type\DurationType;
use EugeneErg\Preparer\Type\IntervalType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;
use InvalidArgumentException;

/**
 * A column of a table schema. Immutable: every method returns a new column.
 * NOT NULL unless nullable(). Strings are case- and accent-sensitive unless they say otherwise, in
 * every dialect; ColumnTemplate gives other defaults.
 *
 *     'id' => Column::bigInt()->identity()->primaryKey(),
 *     'email' => Column::varchar(255)->notNull()->unique(),
 *     'user_id' => Column::bigInt()->references($users->id, onDelete: ReferenceAction::Cascade),
 *
 * @template-covariant T of AbstractType = AbstractType the type of the column's values in queries
 */
final readonly class Column
{
    private function __construct(
        public ColumnType $type,
        public bool $nullable = false,
        public ?Expression $default = null,
        public bool $identity = false,
        public bool $primaryKey = false,
        public bool $unique = false,
        public ?Field $references = null,
        public ReferenceAction $onDelete = ReferenceAction::NoAction,
        public ReferenceAction $onUpdate = ReferenceAction::NoAction,
        /** @var (\Closure(Table): AbstractType)|null computed by the database from the other columns of the row: see generated() */
        public ?\Closure $generated = null,
        /** Of a generated column: kept in the row, or computed when read. */
        public bool $stored = true,
        /** Where it stands: after(), first(). */
        public ?string $after = null,
        public bool $first = false,
        /** Of a unique one: NULLs are equal. */
        public bool $nullsEqual = false,
        /** What is written about it in the database. */
        public ?string $comment = null,
        /** Of its key. */
        public ?Deferrable $deferrable = null,
        /** @var (\Closure(AbstractType): BooleanType)|null what its values are to be: see check() */
        public ?\Closure $check = null,
    ) {
        if ($generated !== null && ($default !== null || $identity)) {
            throw new InvalidArgumentException('A generated column is always computed: it has no DEFAULT and no identity.');
        }
    }

    /** @return self<AbstractType> */
    public static function of(ColumnType $type): self
    {
        /** @var self<AbstractType> */
        return new self($type);
    }

    /** @return self<NumericType> */
    public static function smallInt(): self
    {
        /** @var self<NumericType> */
        return new self(ColumnType::smallInt());
    }

    /**
     * A whole number of 1, 2, 3, 4 or 8 bytes, signed or not.
     *
     * @return self<NumericType>
     */
    public static function integer(int $bytes = 4, bool $unsigned = false): self
    {
        /** @var self<NumericType> */
        return new self(ColumnType::integer($bytes, $unsigned));
    }

    /** @return self<NumericType> 4 or 8 bytes */
    public static function float(int $bytes = 8): self
    {
        /** @var self<NumericType> */
        return new self(ColumnType::float($bytes));
    }

    /**
     * Text of at most $length characters (any without it); $fixed — always $length.
     *
     * @return self<StringType>
     */
    public static function string(?int $length = null, bool $fixed = false, ?int $bytes = null): self
    {
        /** @var self<StringType> */
        return new self(ColumnType::string($length, $fixed, $bytes));
    }

    /** @return self<NumericType> $length bits, an integer */
    public static function bits(int $length): self
    {
        /** @var self<NumericType> */
        return new self(ColumnType::bits($length));
    }

    /** @return self<NumericType> an amount with 2 decimals */
    public static function money(): self
    {
        /** @var self<NumericType> */
        return new self(ColumnType::money());
    }

    /**
     * Some of these values (docs/set.md): MySQL's SET.
     *
     * @param non-empty-list<string> $values
     * @return self<\EugeneErg\Preparer\Type\SetType>
     */
    public static function set(array $values): self
    {
        /** @var self<\EugeneErg\Preparer\Type\SetType> */
        return new self(ColumnType::set($values));
    }

    /** @return self<\EugeneErg\Preparer\Type\InetType> a network address: IPv4 or IPv6, a mask or none */
    public static function inet(): self
    {
        /** @var self<\EugeneErg\Preparer\Type\InetType> */
        return new self(ColumnType::inet());
    }

    /**
     * PostgreSQL's tsvector (docs/search.md): Column::textVector('russian', ['title', 'body']) — generated
     * from the columns; Column::textVector('russian') — filled by others. E15 in MySQL.
     *
     * @param list<string> $sources
     * @return self<\EugeneErg\Preparer\Type\TextVectorType>
     */
    public static function textVector(?string $language = 'simple', array $sources = []): self
    {
        /** @var self<\EugeneErg\Preparer\Type\TextVectorType> */
        return new self(ColumnType::textVector($language, $sources));
    }

    /**
     * A figure (docs/geometry.md): Column::geometry('Point', 4326) — points on the Earth; null for any.
     * With a height — Column::geometry('Point', 4326, Dimension::XYZ), PostGIS only.
     *
     * @return self<\EugeneErg\Preparer\Type\GeometryType>
     */
    public static function geometry(?string $shape = null, ?int $srid = null, ?\EugeneErg\Preparer\Enum\Dimension $dimension = null): self
    {
        /** @var self<\EugeneErg\Preparer\Type\GeometryType> */
        return new self(ColumnType::geometry($shape, $srid, $dimension));
    }

    /**
     * A point of a plane, x and y (docs/geometry.md): PostgreSQL's own point. With a coordinate system — geometry('Point', 4326).
     *
     * @return self<\EugeneErg\Preparer\Type\PointType>
     */
    public static function point(): self
    {
        /** @var self<\EugeneErg\Preparer\Type\PointType> */
        return new self(ColumnType::point());
    }

    /**
     * One outline on a plane, no holes (docs/geometry.md): PostgreSQL's polygon. With holes — geometry('Polygon', 0).
     *
     * @return self<\EugeneErg\Preparer\Type\SolidPolygonType>
     */
    public static function solidPolygon(): self
    {
        /** @var self<\EugeneErg\Preparer\Type\SolidPolygonType> */
        return new self(ColumnType::solidPolygon());
    }

    /**
     * Points on a plane joined one after another, open or closed (docs/geometry.md): PostgreSQL's path.
     *
     * @return self<\EugeneErg\Preparer\Type\PathType>
     */
    public static function path(): self
    {
        /** @var self<\EugeneErg\Preparer\Type\PathType> */
        return new self(ColumnType::path());
    }

    /**
     * Two points on a plane and what is between them (docs/geometry.md): PostgreSQL's lseg.
     *
     * @return self<\EugeneErg\Preparer\Type\SegmentType>
     */
    public static function segment(): self
    {
        /** @var self<\EugeneErg\Preparer\Type\SegmentType> */
        return new self(ColumnType::segment());
    }

    /**
     * A rectangle along the axes on a plane (docs/geometry.md): PostgreSQL's box.
     *
     * @return self<\EugeneErg\Preparer\Type\BoxType>
     */
    public static function box(): self
    {
        /** @var self<\EugeneErg\Preparer\Type\BoxType> */
        return new self(ColumnType::box());
    }

    /**
     * A circle (docs/geometry.md): a centre and a radius on a plane — PostgreSQL's circle.
     *
     * @return self<\EugeneErg\Preparer\Type\CircleType>
     */
    public static function circle(): self
    {
        /** @var self<\EugeneErg\Preparer\Type\CircleType> */
        return new self(ColumnType::circle());
    }

    /**
     * An endless line ax + by + c = 0 on a plane (docs/geometry.md): PostgreSQL's line. With two ends — segment().
     *
     * @return self<\EugeneErg\Preparer\Type\LineType>
     */
    public static function line(): self
    {
        /** @var self<\EugeneErg\Preparer\Type\LineType> */
        return new self(ColumnType::line());
    }

    /** @return self<\EugeneErg\Preparer\Type\InetType> a network: no bits past the mask */
    public static function cidr(): self
    {
        /** @var self<\EugeneErg\Preparer\Type\InetType> */
        return new self(ColumnType::cidr());
    }

    /** @return self<StringType> a MAC address of 6 bytes or of 8 (EUI-64, PostgreSQL's macaddr8) */
    public static function macaddr(int $bytes = 6): self
    {
        /** @var self<StringType> */
        return new self(ColumnType::macaddr($bytes));
    }

    /** @return self<NumericType> 1901…2155 */
    public static function year(): self
    {
        /** @var self<NumericType> */
        return new self(ColumnType::year());
    }

    /**
     * One of $values, sorted in their order: ['new', 'paid'], or a PHP enum, whose cases are read and written then:
     *
     *     'status' => Column::enum(Status::class)
     *     $orders->status->equals(Status::Paid)
     *
     * @param non-empty-list<string>|class-string<\BackedEnum> $values
     * @return self<StringType>
     */
    public static function enum(array|string $values): self
    {
        /** @var self<StringType> */
        return new self(ColumnType::enum($values));
    }

    /**
     * Date and time; $timeZone — a moment in time; $fraction — digits of a second (6 by default).
     *
     * @return self<DateTimeType>
     */
    public static function dateTime(bool $timeZone = false, int $fraction = 6): self
    {
        /** @var self<DateTimeType> */
        return new self(ColumnType::dateTime($timeZone, $fraction));
    }

    /** @return self<StringType> at most $length bytes, or exactly when $fixed */
    public static function bytes(?int $length = null, bool $fixed = false): self
    {
        /** @var self<StringType> */
        return new self(ColumnType::bytes($length, $fixed));
    }

    /** @return self<NumericType> */
    public static function bigInt(): self
    {
        /** @var self<NumericType> */
        return new self(ColumnType::bigInt());
    }

    /** @return self<NumericType> */
    public static function decimal(int $precision, int $scale = 0): self
    {
        /** @var self<NumericType> */
        return new self(ColumnType::decimal($precision, $scale));
    }

    /** @return self<NumericType> */
    public static function real(): self
    {
        /** @var self<NumericType> */
        return new self(ColumnType::real());
    }

    /** @return self<NumericType> */
    public static function double(): self
    {
        /** @var self<NumericType> */
        return new self(ColumnType::double());
    }

    /** @return self<StringType> */
    public static function varchar(int $length): self
    {
        /** @var self<StringType> */
        return new self(ColumnType::varchar($length));
    }

    /** @return self<StringType> */
    public static function char(int $length): self
    {
        /** @var self<StringType> */
        return new self(ColumnType::char($length));
    }

    /** @return self<StringType> */
    public static function text(): self
    {
        /** @var self<StringType> */
        return new self(ColumnType::text());
    }

    /** @return self<BooleanType> */
    public static function boolean(): self
    {
        /** @var self<BooleanType> */
        return new self(ColumnType::boolean());
    }

    /** @return self<DateTimeType> */
    public static function date(): self
    {
        /** @var self<DateTimeType> */
        return new self(ColumnType::date());
    }

    /** @return self<\EugeneErg\Preparer\Type\TimeType> */
    public static function time(): self
    {
        /** @var self<\EugeneErg\Preparer\Type\TimeType> */
        return new self(ColumnType::time());
    }

    /** @return self<DateTimeType> */
    public static function timestamp(): self
    {
        /** @var self<DateTimeType> */
        return new self(ColumnType::timestamp());
    }

    /** @return self<DateTimeType> */
    public static function timestampTz(): self
    {
        /** @var self<DateTimeType> */
        return new self(ColumnType::timestampTz());
    }

    /**
     * A list of values of the element column's type, at most $max of them (docs/arrays.md):
     * Column::array(Column::integer()), Column::array(Column::varchar(50), max: 10).
     * Only the element's type is taken: elements may be NULL.
     *
     * @template E of AbstractType
     * @param self<E> $element
     * @return self<\EugeneErg\Preparer\Type\ArrayType<E>>
     */
    public static function array(self $element, ?int $max = null): self
    {
        /** @var self<\EugeneErg\Preparer\Type\ArrayType<E>> */
        return new self(ColumnType::array(self::plain($element), $max));
    }

    /**
     * A range of $element's values (docs/ranges.md): Column::range(Column::integer()) — int4range.
     *
     * @template E of AbstractType
     * @param self<E> $element
     * @return self<\EugeneErg\Preparer\Type\RangeType<E>>
     */
    public static function range(self $element): self
    {
        /** @var self<\EugeneErg\Preparer\Type\RangeType<E>> */
        return new self(ColumnType::rangeOf(self::plain($element)));
    }

    /**
     * A multirange of these ends (docs/ranges.md): Column::multirange(Column::date()).
     *
     * @template E of AbstractType
     * @param self<E> $element
     * @return self<\EugeneErg\Preparer\Type\MultiRangeType<E>>
     */
    public static function multirange(self $element): self
    {
        /** @var self<\EugeneErg\Preparer\Type\MultiRangeType<E>> */
        return new self(ColumnType::multirangeOf(self::plain($element)));
    }

    /**
     * PostgreSQL's matrix, an array of arrays as such a table keeps it (docs/arrays.md):
     * Column::matrix(Column::integer()) for a column integer[] holding {{1,2},{3,4}}.
     *
     * @template E of AbstractType
     * @param self<E> $element
     * @return self<\EugeneErg\Preparer\Type\ArrayType<\EugeneErg\Preparer\Type\ArrayType<E>>>
     */
    public static function matrix(self $element, ?int $rows = null): self
    {
        /** @var self<\EugeneErg\Preparer\Type\ArrayType<\EugeneErg\Preparer\Type\ArrayType<E>>> */
        return new self(ColumnType::matrix(self::plain($element), $rows));
    }

    /** @return self<MonthsType> an interval of whole months: INTERVAL YEAR TO MONTH */
    public static function months(): self
    {
        /** @var self<MonthsType> */
        return new self(ColumnType::months());
    }

    /** @return self<DurationType> an interval to the microsecond: INTERVAL DAY TO SECOND */
    public static function duration(): self
    {
        /** @var self<DurationType> */
        return new self(ColumnType::duration());
    }

    /** @return self<IntervalType> months and time at once (docs/intervals.md) */
    public static function interval(): self
    {
        /** @var self<IntervalType> */
        return new self(ColumnType::interval());
    }

    /**
     * JSON. $members say what an object of it holds, to be read as columns are, $o->data->client->name:
     *
     *     Column::json(['client' => Column::json(['name' => Column::text()]), 'tags' => Column::array(Column::text())])
     *
     * It is how they are read: what is written is not checked, a member that is not there is NULL.
     *
     * @template M of array<string, Column<AbstractType>> = array<string, Column<AbstractType>>
     * @param M $members
     * @return ($members is array{} ? self<JsonType> : self<JsonType<M>>)
     */
    public static function json(array $members = [], bool $verbatim = false): self
    {
        /** @var self<JsonType> */
        return new self(ColumnType::json($verbatim, array_map(static fn (self $c): ColumnType => $c->type, $members)));
    }

    /** @return self<StringType> */
    public static function uuid(): self
    {
        /** @var self<StringType> */
        return new self(ColumnType::uuid());
    }

    /** @return self<StringType> */
    public static function binary(): self
    {
        /** @var self<StringType> */
        return new self(ColumnType::binary());
    }

    /**
     * The same column with another type: ALTER COLUMN … TYPE keeps NOT NULL and DEFAULT.
     *
     * @return self<AbstractType>
     */
    public function withType(ColumnType $type): self
    {
        return $this->with(type: $type);
    }

    /**
     * 'a' = 'A' in comparisons, sorting and keys, in every dialect.
     *
     * @return self<T>
     */
    public function caseInsensitive(bool $insensitive = true): self
    {
        return $this->with(type: $this->type->caseInsensitive($insensitive));
    }

    /**
     * 'e' = 'é' in comparisons, sorting and keys (MySQL; PostgreSQL has no such type).
     *
     * @return self<T>
     */
    public function accentInsensitive(bool $insensitive = true): self
    {
        return $this->with(type: $this->type->accentInsensitive($insensitive));
    }

    /**
     * A value for a column of this type, where the table is not described and cannot say it:
     *
     *     $rows->update($places, ['at' => Column::point()->value(Point::of(1, 2))])
     *
     * Only in set() of INSERT and UPDATE; in conditions the column says its type: $table->column('at', Column::point()).
     *
     * @param AbstractType|int|float|string|bool|DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null $value
     * @return T
     */
    public function value(AbstractType|int|float|string|bool|DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|array|null $value): AbstractType
    {
        /** @var T */
        return AbstractType::of(new TypedValue($this->type, ($value instanceof AbstractType ? $value : AbstractType::ofValue($value))->expression));
    }

    /** @return self<T> */
    public function withoutDefault(): self
    {
        return $this->with(default: null);
    }

    /**
     * In AlterTable: the column of that name becomes exactly this one — NOT NULL and without DEFAULT unless they are said.
     *
     * @template V of AbstractType = MixedType
     * @param (\Closure(V): AbstractType)|null $using how a value there becomes one of the new type, when the
     *     database does not do it itself: fn ($old) => $old->replace(' y', '')->toInteger()
     */
    public function change(?\Closure $using = null): ColumnChange
    {
        /** @var (\Closure(AbstractType): AbstractType)|null $using */
        return new ColumnChange($this->placed(), after: $this->after, first: $this->first, using: $using);
    }

    /**
     * The place of the column: right after that one. In new Table() they are put in order; of a table that is there only
     * MySQL can do it, PostgreSQL adds a column last (E15).
     *
     * @return self<T>
     */
    public function after(string $column): self
    {
        return $this->with(after: $column, first: false);
    }

    /**
     * Before all the others; as after().
     *
     * @return self<T>
     */
    public function first(): self
    {
        return $this->with(after: null, first: true);
    }

    /**
     * @internal its place is taken
     * @return self<T>
     */
    public function placed(): self
    {
        return $this->with(after: null, first: false);
    }

    /** In AlterTable: only what is said after it changes, the rest of the column stays: Column::keep()->notNull(). */
    public static function keep(): ColumnChange
    {
        return new ColumnChange();
    }

    /** In AlterTable: the column gets that name. */
    public static function rename(string $name): ColumnChange
    {
        return new ColumnChange(newName: $name);
    }

    /** In AlterTable: the column goes, with all that is in it. */
    public static function drop(): ColumnDrop
    {
        return new ColumnDrop();
    }

    /** Columns are NOT NULL already; this only says it where it helps the reader. */
    /** @return self<T> */
    public function notNull(): self
    {
        return $this->with(nullable: false);
    }

    /**
     * Its values are the cases of a PHP enum, while the column is an ordinary one: Column::integer()->cases(Level::class).
     *
     * @param class-string<\BackedEnum> $enum
     *
     * @return self<T>
     */
    public function cases(string $enum): self
    {
        return $this->with(type: $this->type->cases($enum));
    }

    /** NULL allowed: columns are required unless they say so. */
    /** @return self<T> */
    public function nullable(): self
    {
        return $this->with(nullable: true);
    }

    /**
     * A literal, or an expression such as Sql::now().
     *
     * @return self<T>
     */
    public function default(AbstractType|int|float|string|bool|DateTimeInterface|\BackedEnum|null $value): self
    {
        return $this->with(default: $value instanceof AbstractType ? $value->expression : new Literal($value));
    }

    /**
     * Computed by the database from the other columns of the row, GENERATED ALWAYS AS (…); never written.
     *
     *     'total' => Column::decimal(10, 2)->generated(fn (Table $t) => $t->getNumeric('price')->times($t->getNumeric('amount'))),
     *
     * $stored: kept in the row and computed when it is written; false — not kept, computed when read (VIRTUAL): MySQL,
     * PostgreSQL 18 and later.
     *
     * @param \Closure(Table): AbstractType $expression
     * @return self<T>
     */
    public function generated(\Closure $expression, bool $stored = true): self
    {
        return $this->with(generated: $expression, stored: $stored);
    }

    /** Numbered by the database: GENERATED BY DEFAULT AS IDENTITY / AUTO_INCREMENT. */
    /** @return self<T> */
    public function identity(): self
    {
        return $this->with(identity: true, nullable: false);
    }

    /** @return self<T> */
    public function primaryKey(): self
    {
        return $this->with(primaryKey: true, nullable: false);
    }

    /**
     * @param bool $nullsEqual a row with NULL there is one, as with any other value (NULLS NOT DISTINCT, PostgreSQL 15); NULLs differ otherwise
     *
     * @return self<T>
     */
    public function unique(bool $nullsEqual = false): self
    {
        return $this->with(unique: true, nullsEqual: $nullsEqual);
    }

    /**
     * A rule of its values, kept by the database: CHECK. NULL is let through, whether it may be there is notNull(). A column
     * kept in a variable is a type of your own, for any number of tables:
     *
     *     $email = Column::varchar(255)->check(fn ($v) => $v->like('%@%'));
     *
     * Said twice — both.
     *
     * @param \Closure(T): BooleanType $rule
     * @return self<T>
     */
    public function check(\Closure $rule): self
    {
        /** @var \Closure(AbstractType): BooleanType $rule what it is given is a value of this column */
        $before = $this->check;

        return $this->with(check: $before === null ? $rule : static fn (AbstractType $v): BooleanType => $before($v)->and($rule($v)));
    }

    /**
     * What the column is, kept in the database beside it.
     *
     * @return self<T>
     */
    public function comment(string $text): self
    {
        return $this->with(comment: $text === '' ? null : $text);
    }

    /**
     * A foreign key to a column of another table: $users->id.
     *
     * @return self<T>
     */
    public function references(
        AbstractType $column,
        ReferenceAction $onDelete = ReferenceAction::NoAction,
        ReferenceAction $onUpdate = ReferenceAction::NoAction,
    ): self {
        if (!$column->expression instanceof Field) {
            throw new InvalidArgumentException('A foreign key references a column: $table->column.');
        }

        return $this->with(references: $column->expression, onDelete: $onDelete, onUpdate: $onUpdate);
    }

    /**
     * The key is checked at COMMIT, not at each statement: rows may refer to those not there yet, and unique values change
     * places. PostgreSQL's (docs/ddl.md).
     *
     * @param bool $immediate after each statement, until SET CONSTRAINTS says otherwise for the transaction
     * @return self<T>
     */
    public function deferrable(bool $immediate = false): self
    {
        return $this->with(deferrable: $immediate ? Deferrable::Immediate : Deferrable::Deferred);
    }

    /** @internal why deferrable() of it is not known to be of one key; null — it is, or there is none */
    public function notDeferrable(): ?string
    {
        return $this->deferrable === null ? null : match ((int) $this->primaryKey + (int) $this->unique + (int) ($this->references !== null)) {
            1 => null,
            0 => 'DEFERRABLE is of a key: primaryKey(), unique() or references().',
            default => 'The column has several keys: which is DEFERRABLE is said of the table, CONSTRAINT … FOREIGN KEY (…) … DEFERRABLE, $table->foreignKey(…, deferrable: true).',
        };
    }

    /** @param self<AbstractType> $element of an array or a range: a type, and no rule the database could keep */
    private static function plain(self $element): ColumnType
    {
        return $element->check === null ? $element->type : throw new InvalidArgumentException('check() of an element is kept by no database: give the rule to the column.');
    }

    /** @return self<T> */
    private function with(mixed ...$changes): self
    {
        $values = get_object_vars($this);

        foreach ($changes as $name => $value) {
            $values[$name] = $value;
        }

        /** @var self<T> */
        return new self(...$values);
    }
}
