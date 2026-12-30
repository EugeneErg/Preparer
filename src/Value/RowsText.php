<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Value;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Query\Shape;
use EugeneErg\Preparer\Schema\ColumnType;
use UnexpectedValueException;

/**
 * How the rows that came as one value are read (docs/nested.md).
 *
 * @internal
 */
final readonly class RowsText
{
    /**
     * @param array<string, SqlType|ArrayOf|RangeOf|ColumnType|self> $types in the order of the texts
     * @param array<string, true> $bytes the names of those written in hex
     */
    public function __construct(private Shape $shape, private array $types, private array $bytes)
    {
    }

    /** @return list<array<string, mixed>> */
    public function read(?string $json): array
    {
        $rows = $json === null ? [] : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $names = array_keys($this->types);

        return array_map(function (mixed $row) use ($names): array {
            if (!is_array($row) || count($row) !== count($names)) {
                throw new UnexpectedValueException('The rows of a list have come otherwise than they were asked for.');
            }

            $row = array_combine($names, $row);

            foreach (array_intersect_key($row, $this->bytes) as $name => $text) {
                $row[$name] = is_string($text) ? hex2bin(str_starts_with($text, '\\x') ? substr($text, 2) : $text) : null;
            }

            return $this->shape->put(Types::row($row, $this->types));
        }, is_array($rows) ? array_values($rows) : []);
    }
}
