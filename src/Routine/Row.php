<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use Closure;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;
use EugeneErg\Preparer\Type\TimeType;
use InvalidArgumentException;

/**
 * A row of a table that is not read from it: the one a trigger is run for (docs/triggers.md), $new->total, $old->total;
 * $orders->old() and $orders->excluded(). Its columns are read as those of the table are.
 * $new->getNumeric('total') is the same with its type written out.
 *
 * It has no other properties: a column may be named as it likes.
 *
 * @template TColumns of array<string, Column<AbstractType>> = array<string, Column<AbstractType>>
 */
final readonly class Row
{
    /**
     * @internal
     * @param Table<TColumns> $table
     * @param Closure(string, ColumnType): Expression $value of its column
     */
    public function __construct(private Table $table, private Closure $value)
    {
    }

    /**
     * @internal of a trigger
     * @param Table<TColumns> $table
     * @param string $word NEW or OLD, as the database has it
     * @param bool|null $there whether it is in what has happened; null — in none of what the trigger is for
     *
     * @return self<TColumns>
     */
    public static function ofTrigger(Table $table, string $word, ?bool $there): self
    {
        return new self($table, static fn (string $name, ColumnType $of): Expression => match ($there) {
            null => throw new InvalidArgumentException(strtoupper($word) === 'OLD' ? 'There is no old row where one is inserted.' : 'There is no new row where one is deleted.'),
            true => new Argument([$word, $name], $of),
            false => new Literal(null, $of->sqlType()),
        });
    }

    public function __get(string $name): AbstractType
    {
        return $this->column($name, null);
    }

    public function __isset(string $name): bool
    {
        return isset($this->table->getColumns()[$name]);
    }

    public function getInteger(string $name): NumericType
    {
        return $this->typed($name, ColumnType::bigInt(), NumericType::class);
    }

    public function getNumeric(string $name): NumericType
    {
        return $this->typed($name, ColumnType::numeric(), NumericType::class);
    }

    public function getString(string $name): StringType
    {
        return $this->typed($name, ColumnType::text(), StringType::class);
    }

    public function getBoolean(string $name): BooleanType
    {
        return $this->typed($name, ColumnType::boolean(), BooleanType::class);
    }

    public function getDateTime(string $name): DateTimeType
    {
        return $this->typed($name, ColumnType::dateTime(), DateTimeType::class);
    }

    public function getTime(string $name): TimeType
    {
        return $this->typed($name, ColumnType::time(6), TimeType::class);
    }

    /** @param ColumnType|null $type of a table that is not described */
    private function column(string $name, ?ColumnType $type): AbstractType
    {
        $columns = $this->table->getColumns();

        if ($columns !== [] && !isset($columns[$name])) {
            throw new InvalidArgumentException(sprintf('"%s" has no column "%s": it has %s.', $this->table->getName(), $name, implode(', ', array_keys($columns))));
        }

        $of = ($columns[$name] ?? null)->type ?? $type ?? ColumnType::raw('unknown');

        return AbstractType::of(($this->value)($name, $of));
    }

    /**
     * @template T of AbstractType
     * @param class-string<T> $class
     * @return T
     */
    private function typed(string $name, ColumnType $type, string $class): AbstractType
    {
        $value = $this->column($name, $type);

        return $value instanceof $class ? $value : throw new InvalidArgumentException(sprintf('The column "%s" is %s.', $name, $value->expression->sqlType()->value));
    }
}
