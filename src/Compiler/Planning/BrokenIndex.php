<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Planning;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\PostgresReading;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Plan\Answer;
use EugeneErg\Preparer\Plan\Result;
use Generator;
use Throwable;

/**
 * What CREATE INDEX CONCURRENTLY of PostgreSQL leaves when it fails: an index that serves nothing and holds the name
 * (docs/ddl.md). Dropped at once, or before the next try when the connection was lost.
 *
 * @internal
 */
final readonly class BrokenIndex
{
    /** The name is taken: not by what this try has left. */
    private const TAKEN = '42P07';

    public function __construct(private PostgresReading $reading, private CreateIndex $index)
    {
    }

    /**
     * @param Generator<int, CompiledQuery, Answer, Result> $creating
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    public function around(Generator $creating): Generator
    {
        yield from $this->drop();

        try {
            return yield from $creating;
        } catch (Throwable $e) {
            if (!$e instanceof QueryException || $e->sqlState() !== self::TAKEN) {
                try {
                    yield from $this->drop();
                } catch (Throwable) {
                    // what went wrong first is told; the next try drops it
                }
            }

            throw $e;
        }
    }

    /** @return Generator<int, CompiledQuery, Answer, void> */
    private function drop(): Generator
    {
        $answer = yield $this->reading->asked($this->reading->brokenIndexSql(), [$this->index->name, $this->index->table->getName(), $this->index->table->getSchema()]);
        $schema = $answer->rows()[0]['schema'] ?? null;

        if (is_string($schema)) {
            yield new CompiledQuery('DROP INDEX CONCURRENTLY IF EXISTS ' . $this->reading->name($this->index->name, $schema));
        }
    }
}
