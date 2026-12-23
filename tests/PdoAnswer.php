<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Preparer\Plan\Answer;
use PDO;
use PDOStatement;

final readonly class PdoAnswer implements Answer
{
    public function __construct(private PDO $pdo, private ?PDOStatement $result)
    {
    }

    public function rows(): array
    {
        /** @var list<array<string, mixed>> */
        return $this->result?->fetchAll(PDO::FETCH_ASSOC) ?? [];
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
        $columns = [];

        for ($i = 0; $this->result !== null && $i < $this->result->columnCount(); $i++) {
            $meta = $this->result->getColumnMeta($i);
            $columns += is_array($meta) ? [(string) $meta['name'] => $meta] : [];
        }

        return $columns;
    }
}
