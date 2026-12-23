<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use EugeneErg\Preparer\Plan\Answer;
use Generator;
use PDO;
use PDOStatement;

/**
 * What PDO has of an answer, as plans read it.
 *
 * @internal
 */
final readonly class PdoAnswer implements Answer
{
    /** @param PDOStatement|null $result null for several statements sent as one: they answer nothing */
    public function __construct(private PDO $pdo, private ?PDOStatement $result)
    {
    }

    public function rows(): array
    {
        return iterator_to_array($this->each(), false);
    }

    /** @return Generator<int, array<string, mixed>> */
    public function each(): Generator
    {
        while ($this->result !== null && ($row = $this->result->fetch(PDO::FETCH_ASSOC)) !== false) {
            /** @var array<string, mixed> $row */
            yield $row;
        }
    }

    public function count(): int
    {
        return $this->result?->rowCount() ?? 0;
    }

    public function lastId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    public function columns(): array
    {
        if ($this->result === null) {
            return [];
        }

        $columns = [];

        for ($i = 0, $n = $this->result->columnCount(); $i < $n; $i++) {
            $meta = $this->result->getColumnMeta($i);

            if (is_array($meta)) {
                $columns[(string) $meta['name']] = $meta;
            }
        }

        return $columns;
    }

    public function close(): void
    {
        $this->result?->closeCursor();
    }
}
