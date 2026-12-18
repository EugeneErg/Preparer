<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use DateTimeInterface;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;
use InvalidArgumentException;

/**
 * A column of a table schema. Immutable: every method returns a new column.
 * NULL is allowed unless notNull() or primaryKey(), as in SQL.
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
    ) {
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

    /** @return self<NumericType> */
    public static function integer(): self
    {
        /** @var self<NumericType> */
        return new self(ColumnType::integer());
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

    /** @return self<StringType> */
    public static function time(): self
    {
        /** @var self<StringType> */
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

    /** @return self<StringType> */
    public static function json(): self
    {
        /** @var self<StringType> */
        return new self(ColumnType::json());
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

    /** @return self<T> */
    public function withoutDefault(): self
    {
        return $this->with(default: null);
    }

    /** Columns are NOT NULL already; this only says it where it helps the reader. */
    /** @return self<T> */
    public function notNull(): self
    {
        return $this->with(nullable: false);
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
    public function default(AbstractType|int|float|string|bool|DateTimeInterface|null $value): self
    {
        return $this->with(default: $value instanceof AbstractType ? $value->expression : new Literal($value));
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

    /** @return self<T> */
    public function unique(): self
    {
        return $this->with(unique: true);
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
