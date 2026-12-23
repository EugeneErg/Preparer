<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Schema\ColumnType;
use PDO;
use PDOStatement;

/**
 * The database's answers as PHP values.
 *
 * @internal
 */
final class Results
{
    public function __construct(private readonly SchemaReading $reading)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(PDOStatement $result, CompiledQuery $query): array
    {
        return iterator_to_array($this->each($result, $query), false);
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function each(PDOStatement $result, CompiledQuery $query): \Generator
    {
        $types = $this->types($result, $query->columns);

        while (($row = $result->fetch(PDO::FETCH_ASSOC)) !== false) {
            /** @var array<string, mixed> $row */
            yield Types::row($row, $types);
        }
    }

    /**
     * The types of the result's columns: ours where the query knows them, otherwise the type the database
     * names in its answer (a column of a table not described: new Table('users')). No query is made for it.
     *
     * @param array<string, SqlType|ArrayOf|RangeOf|ColumnType> $known
     * @return array<string, SqlType|ArrayOf|RangeOf|ColumnType>
     */
    public function types(PDOStatement $result, array $known): array
    {
        $types = $known;

        for ($i = 0, $n = $result->columnCount(); $i < $n; $i++) {
            $meta = $result->getColumnMeta($i);

            if ($meta === false || ($types[(string) $meta['name']] ?? SqlType::Unknown) !== SqlType::Unknown) {
                continue;
            }

            $types[(string) $meta['name']] = $this->reading->resultType($meta);
        }

        return $types;
    }
}
