<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Plan;

use Closure;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Value\Types;

/** What came of a plan: the rows with values of PHP types, and how many were changed. */
final class Result
{
    /** @param list<array<string, mixed>>|Closure(): list<array<string, mixed>> $rows */
    public function __construct(private array|Closure $rows, public readonly int $count)
    {
    }

    /** The answer to one query; its rows are read when they are asked for. */
    public static function of(Answer $answer, CompiledQuery $query, SchemaReading $reading): self
    {
        if ($query->counted !== null) {
            $count = $answer->rows()[0][$query->counted] ?? 0;

            return new self([], is_numeric($count) ? (int) $count : 0);
        }

        return new self(static fn (): array => array_map(self::typed($answer, $query, $reading), $answer->rows()), $answer->count());
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        return $this->rows instanceof Closure ? $this->rows = ($this->rows)() : $this->rows;
    }

    /**
     * What makes a row of the driver one of PHP types: for who reads an answer by itself, row after row (a cursor).
     *
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    public static function typed(Answer $answer, CompiledQuery $query, SchemaReading $reading): Closure
    {
        $types = self::types($answer->columns(), $query->columns, $reading);

        $shape = $query->shape;

        return $shape === null || $shape->isFlat
            ? static fn (array $row): array => Types::row($row, $types)
            : static fn (array $row): array => $shape->put(Types::row($row, $types));
    }

    /**
     * The types of the columns: ours where the query knows them, otherwise the type the database names in its answer
     * (a column of a table not described: new Table('users')). No query is made for it.
     *
     * @internal
     *
     * @param array<string, array<string, mixed>> $columns see Answer::columns()
     * @param array<string, SqlType|ArrayOf|RangeOf|ColumnType|\EugeneErg\Preparer\Value\RowsText> $known
     * @return array<string, SqlType|ArrayOf|RangeOf|ColumnType|\EugeneErg\Preparer\Value\RowsText>
     */
    public static function types(array $columns, array $known, SchemaReading $reading): array
    {
        foreach ($columns as $name => $meta) {
            if (($known[$name] ?? SqlType::Unknown) === SqlType::Unknown) {
                $known[$name] = $reading->resultType($meta);
            }
        }

        return $known;
    }
}
