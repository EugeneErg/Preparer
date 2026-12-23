<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;
use InvalidArgumentException;

/**
 * The row a trigger is run for (docs/triggers.md): $new->total, $old->total, as $table->total is.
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
     * @param string $word NEW or OLD, as the database has it
     * @param bool|null $there whether it is in what has happened; null — in none of what the trigger is for
     */
    public function __construct(private Table $table, private string $word, private ?bool $there)
    {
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

    /** @param ColumnType|null $type of a table that is not described */
    private function column(string $name, ?ColumnType $type): AbstractType
    {
        $columns = $this->table->getColumns();

        if ($this->there === null) {
            throw new InvalidArgumentException(strtoupper($this->word) === 'OLD' ? 'There is no old row where one is inserted.' : 'There is no new row where one is deleted.');
        }

        if ($columns !== [] && !isset($columns[$name])) {
            throw new InvalidArgumentException(sprintf('"%s" has no column "%s": it has %s.', $this->table->getName(), $name, implode(', ', array_keys($columns))));
        }

        $of = ($columns[$name] ?? null)->type ?? $type ?? ColumnType::raw('unknown');

        return AbstractType::of($this->there ? new Argument([$this->word, $name], $of) : new Literal(null, $of->sqlType()));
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
