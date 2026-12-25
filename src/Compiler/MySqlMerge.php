<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Compiler\Placement\Repeat;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\DefaultValue;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\AnyOf;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Plan\Answer;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeClause;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use Generator;

/**
 * MERGE, which MySQL has not: a few statements of one transaction in its place (docs/merge.md). Which row falls to which
 * clause is decided first, for all of them; then the new rows are inserted, and the others changed by their keys.
 *
 * @internal
 */
final class MySqlMerge
{
    /** @param array<string, int|float|string|bool|\DateInterval|null> $bind */
    public function __construct(private readonly Database $database, private readonly array $bind)
    {
    }

    /**
     * @param Table $known the table merged into with its columns and keys
     *
     * @return Generator<int, CompiledQuery, Answer, int> how many rows are inserted, updated and deleted
     */
    public function merge(MergeQuery $merge, Table $known): Generator
    {
        $this->checkSame($merge);
        // read by itself, one portion would see what another has changed
        $size = $this->ofItself($merge) ? 60000 : MySqlReturning::PORTION;
        $changed = array_merge([], ...array_map(static fn (MergeClause $c): array => $c->matched ? array_map('strval', array_keys($c->set ?? [])) : [], $merge->getClauses()));
        $matched = $this->clauses($merge, true);
        $key = $matched === [] ? [] : MySqlReturning::keyOf($known, $changed, 'MERGE into');
        $fields = array_map(static fn (string $n): Field => new Field($merge->into, $n, ($known->getColumns()[$n] ?? null)?->type->sqlType() ?? SqlType::Unknown), $key);
        $rows = [];
        $seen = [];

        foreach ($matched as $i => [, $when]) {
            $rows[$i] = yield from $this->keys($merge, $fields, $when);

            foreach ($rows[$i] as $row) {
                $id = serialize(array_map(static fn (Literal $v): mixed => $v->value, $row));

                if (isset($seen[$id])) {
                    throw new QueryException(
                        $this->compile($this->pairs($merge, $fields, $when)),
                        sprintf('MERGE command cannot affect a row of "%s" a second time.', $merge->into->getName()),
                        '21000',
                    );
                }

                $seen[$id] = true;
            }
        }

        $count = yield from $this->insert($merge);

        foreach ($matched as $i => [$clause, $when]) {
            foreach ($rows[$i] === [] ? [] : array_chunk($rows[$i], $size) as $portion) {
                $these = new BooleanType(MySqlReturning::anyOf($fields, $portion));
                $changed = (new Rows())->from($merge->into)->where($these);
                yield $this->compile($clause->set === null
                    ? $changed->delete($merge->into)
                    : ($when === null ? $changed : $changed->where($when))->from($merge->using, $merge->on)->update($merge->into, $clause->set))->bind($this->bind);
                $count += count($portion);
            }
        }

        return $count;
    }

    /**
     * The clauses that do something, each with the whole of its condition: none before it holds.
     *
     * @return list<array{MergeClause, ?BooleanType}>
     */
    private function clauses(MergeQuery $merge, bool $matched): array
    {
        $result = [];
        $before = null;

        foreach ($merge->getClauses() as $clause) {
            if ($clause->matched !== $matched) {
                continue;
            }

            if (!$clause->nothing) {
                $result[] = [$clause, $before === null ? $clause->when : ($clause->when === null ? $before : $before->and($clause->when))];
            }

            // unknown is not met
            $not = $clause->when?->isTrue()->not();
            $before = $before === null ? $not : ($not === null ? $before : $before->and($not));
        }

        return $result;
    }

    /**
     * @param list<Field> $fields
     *
     * @return Generator<int, CompiledQuery, Answer, list<list<Literal>>>
     */
    private function keys(MergeQuery $merge, array $fields, ?BooleanType $when): Generator
    {
        $answer = yield $this->compile($this->pairs($merge, $fields, $when))->bind($this->bind);

        return array_map(static fn (array $row): array => array_map(MySqlReturning::literal(...), array_values($row)), $answer->rows());
    }

    /**
     * The rows of a clause by their keys, held until the end of the transaction.
     *
     * @param list<Field> $fields
     */
    private function pairs(MergeQuery $merge, array $fields, ?BooleanType $when): SelectQuery
    {
        $select = [];

        foreach ($fields as $i => $field) {
            $select[MySqlReturning::KEY . $i] = AbstractType::of($field);
        }

        $query = (new Rows())->from($merge->into)->from($merge->using, $merge->on)->lock(LockMode::Update, LockWait::Wait, $merge->into);

        return new SelectQuery($select, $when === null ? $query : $query->where($when));
    }

    /** @return Generator<int, CompiledQuery, Answer, int> */
    private function insert(MergeQuery $merge): Generator
    {
        $clauses = $this->clauses($merge, false);

        if ($clauses === []) {
            return 0;
        }

        $rows = (new Rows())->from($merge->using)->where((new Rows())->from($merge->into)->where($merge->on)->exists()->not());
        $set = $clauses[0][0]->set ?? [];

        if (count($clauses) === 1) {
            $rows = $clauses[0][1] === null ? $rows : $rows->where($clauses[0][1]);
            $set = array_filter($set, static fn (AbstractType $v): bool => !$v->expression instanceof DefaultValue); // what is not named is of its default

            if ($set === []) {
                throw self::refused('MERGE … INSERT DEFAULT VALUES: INSERT … SELECT of no columns is not of MySQL.');
            }
        } else {
            $when = array_map(static fn (array $c): \EugeneErg\Preparer\Expression\Expression => ($c[1] ?? new BooleanType(new Literal(true)))->expression, $clauses);
            $rows = $rows->where(new BooleanType(new AnyOf(...$when)));

            foreach ($clauses as [$clause]) {
                $other = $clause->set ?? [];

                if (array_diff_key($set, $other) !== [] || array_diff_key($other, $set) !== [] || array_filter($other, static fn (AbstractType $v): bool => $v->expression instanceof DefaultValue) !== []) {
                    throw self::refused('Two clauses of MERGE that insert different columns: name the same ones in both, without DEFAULT.');
                }
            }

            foreach (array_keys($set) as $name) {
                $arms = [];

                foreach ($clauses as $i => [$clause]) {
                    array_push($arms, $when[$i], ($clause->set[$name] ?? throw new \LogicException('No such column.'))->expression);
                }

                $set[$name] = AbstractType::of(new CaseWhen(...$arms));
            }
        }

        $answer = yield $this->compile($rows->insert($merge->into->copy(), $set))->bind($this->bind);

        return $answer->count();
    }

    /**
     * The rows of USING and the conditions are read by several statements, and each has to see the same: three rows by
     * chance would be other three for the INSERT than for the UPDATE.
     */
    private function checkSame(MergeQuery $merge): void
    {
        $readings = $this->clauses($merge, false) === [] ? 0 : 1;

        foreach ($this->clauses($merge, true) as [$clause]) {
            $readings += $clause->set === null ? 1 : 2; // which rows, and what of them
        }

        if ($readings < 2) {
            return;
        }

        $conditions = [$merge->on, ...array_filter(array_map(static fn (MergeClause $c): ?BooleanType => $c->when, $merge->getClauses()))];
        $rows = (new Rows())->from($merge->using);

        foreach ($conditions as $condition) {
            if (Repeat::volatile($condition->expression)) {
                throw self::refused('MERGE by a condition that is another each time: it is asked by several statements here.');
            }
        }

        if (Repeat::differs($rows)) {
            throw self::refused('MERGE from rows that are others each time, random() or a limit without a full order: they are read by several statements here. Order them by a unique key of a described table, or put them into a table first.');
        }
    }

    /** Merged into itself: a statement would see what the ones before it have done. */
    private function ofItself(MergeQuery $merge): bool
    {
        if ($merge->getClauses() === []) {
            throw new \LogicException('A MERGE without WHEN does nothing.');
        }

        $sources = $merge->using instanceof Rows ? Walk::allSources($merge->using) : [$merge->using];
        $itself = array_filter($sources, static fn ($s): bool => $s instanceof Table && $s->getName() === $merge->into->getName() && $s->getSchema() === $merge->into->getSchema());
        $changes = array_filter($merge->getClauses(), static fn (MergeClause $c): bool => $c->set !== null);

        if ($itself !== [] && count($changes) > 1) {
            throw self::refused(sprintf('MERGE into "%s" from itself by several clauses: the later would see what the first has done.', $merge->into->getName()));
        }

        return $itself !== [];
    }

    private function compile(Statement $statement): CompiledQuery
    {
        return Compilation::compile($statement, $this->database);
    }

    private static function refused(string $why): PlacementException
    {
        return new PlacementException(PlacementError::FeatureNotSupported, $why);
    }
}
