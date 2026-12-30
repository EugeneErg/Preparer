<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Plan;

use Closure;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Planning\StandardPlanner;
use EugeneErg\Preparer\Query\Statement;
use Generator;
use Throwable;

/**
 * How a statement is carried out: the queries to send, one after another. Mostly there is one; where a database cannot
 * do it so there are several, and what the next is may depend on the answer to the last. Nothing is sent from here: who
 * runs the plan sends, and holds the transaction (docs/plan.md).
 *
 *     $result = $plan->run(fn (CompiledQuery $q): Answer => …);
 */
final readonly class Plan
{
    /**
     * @internal Compiler::plan() makes it
     *
     * @param CompiledQuery|null $compiled the statement's text where it is known already
     */
    public function __construct(
        public Transaction $transaction,
        private Statement|CompiledQuery $statement,
        private StandardPlanner $planner,
        private ?CompiledQuery $compiled = null,
    ) {
    }

    /**
     * Goes through the plan: each query to $send, its answer to the plan. A query that fails ends it, after what has to
     * be put back is; its exception comes out as it is.
     *
     * A query of several statements() is to be sent as one text where the database takes it so: then they are all done
     * even if the connection is lost between them.
     *
     * @param Closure(CompiledQuery): Answer $send
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind values for :name parameters left open
     * @param bool $inTransaction whether one is open: a query may be written otherwise in it (docs/search.md)
     */
    public function run(Closure $send, array $bind = [], bool $inTransaction = false): Result
    {
        return self::through($this->start($bind, $inTransaction), $send);
    }

    /**
     * The same by hand, to go through it otherwise: current() is the query, send() takes its answer, throw() its
     * failure, getReturn() is the result. It is to be gone through to its end.
     *
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    public function start(array $bind = [], bool $inTransaction = false): Generator
    {
        return $this->planner->steps($this->statement, $this->compiled, $bind, $inTransaction);
    }

    /**
     * The text of the statement. Unlike Compiler::compile(), what it lacks is asked of the database: a table that is not
     * described.
     *
     * @param Closure(CompiledQuery): Answer $send
     */
    public function compile(Closure $send, bool $inTransaction = false): CompiledQuery
    {
        return self::through($this->planner->text($this->statement, $this->compiled, $inTransaction), $send);
    }

    /**
     * Whether after an error nothing of it is left, run as $transaction says: the same can be tried again. Not so where it
     * can stop halfway, DDL that takes several statements in MySQL. What the plan cleans up by itself is not left: the
     * broken index of CREATE INDEX CONCURRENTLY.
     *
     * @param Closure(CompiledQuery): Answer $send
     */
    public function isAtomic(Closure $send): bool
    {
        return self::through($this->planner->isAtomic($this->statement, $this->compiled), $send);
    }

    /**
     * @internal
     *
     * @template T
     * @param Generator<int, CompiledQuery, Answer, T> $steps
     * @param Closure(CompiledQuery): Answer $send
     * @return T
     */
    public static function through(Generator $steps, Closure $send): mixed
    {
        while ($steps->valid()) {
            try {
                $answer = $send($steps->current());
            } catch (Throwable $e) {
                $steps->throw($e);

                continue;
            }

            $steps->send($answer);
        }

        return $steps->getReturn();
    }
}
