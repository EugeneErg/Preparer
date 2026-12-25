<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use DateTimeInterface;
use EugeneErg\Preparer\Enum\Bounds;
use EugeneErg\Preparer\Range;
use InvalidArgumentException;

/**
 * How a table is laid in parts, by one column: $table->partitionByRange('at', […]) (docs/partitions.md).
 *
 * @phpstan-type Part Range|Partition|list<int|string|bool|DateTimeInterface|null>
 */
final readonly class Partitioning
{
    /**
     * @internal
     * @param array<string, Part> $parts by the ends of their names; of a hash none
     * @param int $count of a hash
     */
    public function __construct(public PartitionKind $kind, public string $column, public array $parts, public int $count = 0)
    {
        if ($kind === PartitionKind::Hash) {
            if ($count < 1) {
                throw new InvalidArgumentException('By a hash there is one partition or more.');
            }

            return;
        }

        if ($parts === []) {
            throw new InvalidArgumentException('Partitions are given by their names: [\'y2026\' => Range::of(\'2026-01-01\', \'2027-01-01\')].');
        }

        foreach ($parts as $name => $part) {
            self::check($kind, (string) $name, $part);
        }
    }

    /**
     * @internal
     * @param Part $part
     */
    public static function check(?PartitionKind $kind, string $name, Range|Partition|array $part): void
    {
        $wrong = match (true) {
            $part instanceof Partition => $kind !== null && $part !== Partition::Rest ? 'drop() and detach() are of AlterTable.' : null,
            $part instanceof Range => match (true) {
                $kind === PartitionKind::List => 'by a list it is the values: [\'ru\', \'by\'].',
                $part->empty => 'an empty range holds no rows.',
                $part->upper !== null && $part->bounds->upperIn() || $part->lower !== null && $part->bounds->lowerIn() === false => 'a range is with its lower end and without the upper one, [from, to).',
                default => null,
            },
            $kind === PartitionKind::Range => 'by a range it is Range::of(from, to).',
            $part === [] => 'a list of no values.',
            default => null,
        };

        if ($wrong !== null) {
            throw new InvalidArgumentException(sprintf('The partition "%s": %s', $name, $wrong));
        }
    }
}
