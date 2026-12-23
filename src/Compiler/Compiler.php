<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Plan\Plan;
use EugeneErg\Preparer\Query\Statement;

interface Compiler
{
    /**
     * The statement as text.
     *
     * @throws PlacementException when the query is ambiguous or not expressible (docs/placement.md, §4)
     */
    public function compile(Statement $statement): CompiledQuery;

    /**
     * How the statement is carried out: the queries to send one after another, and what they need of a transaction
     * (docs/plan.md). It takes more than compile() does: RETURNING and MERGE of MySQL are several queries.
     *
     * @throws PlacementException
     */
    public function plan(Statement|CompiledQuery $statement): Plan;

    /** How the database's answers about its schema are asked for and read. */
    public function schema(): SchemaReading;
}
