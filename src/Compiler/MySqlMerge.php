<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Compiler\Placement\Repeat;
use EugeneErg\Preparer\Compiler\Placement\Unwind;
use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\Overriding;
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
use EugeneErg\Preparer\Query\MergeCase;
use EugeneErg\Preparer\Query\MergeClause;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use Generator;

/**
 * MERGE, which MySQL has not: a few statements of one transaction in its place (docs/merge.md).
 *
 * With one action for each case it is three statements: rows without a pair in the source are changed or deleted, then
 * those with a pair changed, then the new ones inserted; none of them sees what the ones before it have done. Otherwise
 * which row falls to which clause is decided first, for all of them; then the new rows are inserted, and the others
 * changed by their keys.
 *
 * @internal
 */
final class MySqlMerge
{
    /** @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind */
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
        $itself = $this->ofItself($merge);
        $this->checkSame($merge);

        return $itself || !$this->isShort($merge, $known)
            ? (yield from $this->byKeys($merge, $known, $itself))[0]
            : yield from $this->short($merge);
    }

    /**
     * The same, and what the rows are now; those deleted — what they were.
     *
     * @return Generator<int, CompiledQuery, Answer, list<array{Answer, list<array<string, mixed>>, CompiledQuery}>>
     */
    public function returned(MergeQuery $merge, Table $known): Generator
    {
        $itself = $this->ofItself($merge);
        $this->checkSame($merge);
        $body = (new Unwind())->statement($merge)->body;

        foreach ($body instanceof Plain\Merge ? $body->returning : [] as $name => $value) {
            if (Plain\Reading::old($value) !== []) {
                throw self::refused(sprintf('"%s" of what MERGE returns: what a row was before it.', $name));
            }
        }

        $using = Walk::subtreeSources($merge->using);

        foreach ($merge->getReturning() as $name => $value) {
            if (array_filter(Walk::sources($value->expression), static fn (Source $s): bool => in_array($s, $using, true)) !== []) {
                throw self::refused(sprintf('"%s" of what MERGE returns: only values of "%s", its rows are read by themselves when they are changed.', $name, $merge->into->getName()));
            }

            if (self::copies($merge->into, self::within($value)) !== []) {
                throw self::refused(sprintf('"%s" of what MERGE returns reads "%s" once more: it would see it half changed.', $name, $merge->into->getName()));
            }
        }

        return (yield from $this->byKeys($merge, $known, $itself))[1];
    }

    // ---------------------------------------------------------------- one action for each case

    private function isShort(MergeQuery $merge, Table $known): bool
    {
        $pairs = $this->clauses($merge, MergeCase::Matched);
        $alone = $this->clauses($merge, MergeCase::NotMatchedBySource);

        if (count($pairs) > 1 || count($alone) > 1) {
            return false;
        }

        $changed = [];

        foreach ([...$pairs, ...$alone] as [$clause]) {
            $changed = [...$changed, ...array_map('strval', array_keys($clause->set ?? []))];
        }

        // changed, a row would have another pair or none
        $paired = Walk::columnsOf($merge->on->expression, $merge->into);

        foreach ($paired as $name) {
            if (in_array($name, $changed, true) || $changed !== [] && ($known->getColumns()[$name] ?? null)?->generated !== null) {
                return false;
            }
        }

        // deleted, a row would be inserted anew; by a value of its pair the database itself sees that there are two of them
        foreach ($pairs as [$clause]) {
            $read = array_merge([], ...array_map(static fn (AbstractType $v): array => Walk::sources($v->expression), array_values($clause->set ?? [])));

            if (array_filter($read, static fn ($s): bool => $s !== $merge->into) === []) {
                return false;
            }
        }

        return true;
    }

    /** @return Generator<int, CompiledQuery, Answer, int> */
    private function short(MergeQuery $merge): Generator
    {
        $count = 0;

        foreach ($this->clauses($merge, MergeCase::NotMatchedBySource) as [$clause, $when]) {
            $rows = $this->alone($merge, $when);
            $count += (yield $this->compile($clause->set === null ? $rows->delete($merge->into) : $rows->update($merge->into, $clause->set))->bind($this->bind))->count();
        }

        foreach ($this->clauses($merge, MergeCase::Matched) as [$clause, $when]) {
            $rows = $this->paired($merge, $when);
            $count += (yield $this->compile($rows->update($merge->into, $clause->set ?? []))->bind($this->bind))->count();
        }

        return $count + (yield from $this->insert($merge));
    }

    /** The rows of the table that have a pair. */
    private function paired(MergeQuery $merge, ?BooleanType $when): Rows
    {
        $rows = (new Rows())->from($merge->into)->from($merge->using, $merge->on);

        return $when === null ? $rows : $rows->where($when);
    }

    /** The rows of the table that have none. */
    private function alone(MergeQuery $merge, ?BooleanType $when): Rows
    {
        $rows = (new Rows())->from($merge->into)->where((new Rows())->from($merge->using)->where($merge->on)->exists()->not());

        return $when === null ? $rows : $rows->where($when);
    }

    // ---------------------------------------------------------------- by the keys of the rows

    /**
     * @param bool $itself merged into itself
     *
     * @return Generator<int, CompiledQuery, Answer, array{int, list<array{Answer, list<array<string, mixed>>, CompiledQuery}>}> how many rows, and what is returned of them
     */
    private function byKeys(MergeQuery $merge, Table $known, bool $itself): Generator
    {
        // read by itself, one portion would see what another has changed
        $size = $itself ? 60000 : MySqlReturning::PORTION;
        $there = [...$this->clauses($merge, MergeCase::Matched), ...$this->clauses($merge, MergeCase::NotMatchedBySource)];
        $changed = array_merge([], ...array_map(static fn (array $c): array => array_map('strval', array_keys($c[0]->set ?? [])), $there));
        $key = $there === [] ? [] : MySqlReturning::keyOf($known, $changed, 'MERGE into');
        $fields = self::fields($merge, $known, $key);
        $rows = [];
        $seen = [];

        foreach ($there as $i => [$clause, $when]) {
            $these = $clause->case === MergeCase::Matched ? $this->paired($merge, $when) : $this->alone($merge, $when);
            $reading = $this->compile($these->lock(LockMode::Update, LockWait::Wait, $merge->into)->select(self::keys($fields)));
            $rows[$i] = self::literals(yield $reading->bind($this->bind));

            foreach ($rows[$i] as $row) {
                $id = serialize(array_map(static fn (Literal $v): mixed => $v->value, $row));

                if (isset($seen[$id])) {
                    throw new QueryException($reading, sprintf('MERGE command cannot affect a row of "%s" a second time.', $merge->into->getName()), '21000');
                }

                $seen[$id] = true;
            }
        }

        // a row without a pair is nobody's pair: it goes before a new one comes in its place, by the same key
        $first = array_filter($there, static fn (array $c): bool => $c[0]->case === MergeCase::NotMatchedBySource && $c[0]->set === null);
        $count = 0;
        $returned = [];

        foreach ($first as $i => [$clause, $when]) {
            $count += count($rows[$i]);
            $returned = [...$returned, ...yield from $this->change($merge, $clause, $when, $fields, $rows[$i], $size)];
        }

        [$new, $read] = yield from $this->inserted($merge, $known);
        $count += $new;
        $returned = [...$returned, ...$read];

        foreach (array_diff_key($there, $first) as $i => [$clause, $when]) {
            $count += count($rows[$i]);
            $returned = [...$returned, ...yield from $this->change($merge, $clause, $when, $fields, $rows[$i], $size)];
        }

        return [$count, $returned];
    }

    /**
     * @param list<Field> $fields the key
     * @param list<list<Literal>> $rows their keys
     * @param int<1, max> $size
     *
     * @return Generator<int, CompiledQuery, Answer, list<array{Answer, list<array<string, mixed>>, CompiledQuery}>> what is returned of them
     */
    private function change(MergeQuery $merge, MergeClause $clause, ?BooleanType $when, array $fields, array $rows, int $size): Generator
    {
        $returned = [];

        foreach ($rows === [] ? [] : array_chunk($rows, $size) as $portion) {
            $these = new BooleanType(MySqlReturning::anyOf($fields, $portion));

            if ($clause->set === null) {
                $returned = [...$returned, ...yield from $this->read($merge, $these)];
                yield $this->compile((new Rows())->from($merge->into)->where($these)->delete($merge->into))->bind($this->bind);
            } else {
                $changing = $clause->case === MergeCase::Matched ? $this->paired($merge, $when) : (new Rows())->from($merge->into);
                yield $this->compile($changing->where($these)->update($merge->into, $clause->set))->bind($this->bind);
                $returned = [...$returned, ...yield from $this->read($merge, $these)];
            }
        }

        return $returned;
    }

    /** @return Generator<int, CompiledQuery, Answer, list<array{Answer, list<array<string, mixed>>, CompiledQuery}>> */
    private function read(MergeQuery $merge, BooleanType $these): Generator
    {
        if ($merge->getReturning() === []) {
            return [];
        }

        $query = $this->compile((new Rows())->from($merge->into)->where($these)->select($merge->getReturning()));
        $answer = yield $query->bind($this->bind);

        return [[$answer, $answer->rows(), $query]];
    }

    /** @return Generator<int, CompiledQuery, Answer, array{int, list<array{Answer, list<array<string, mixed>>, CompiledQuery}>}> */
    private function inserted(MergeQuery $merge, Table $known): Generator
    {
        $new = $merge->getReturning() === [] ? null : $this->new($merge);

        if ($new === null) {
            return [yield from $this->insert($merge), []];
        }

        [$rows, $set] = $new;
        $key = null;

        foreach ($known->getKeys() as $names) {
            $key ??= $names !== [] && array_diff($names, array_map('strval', array_keys($set))) === [] ? $names : null;
        }

        if ($key === null) {
            throw self::refused(sprintf('What MERGE has inserted into "%s": the rows are found again by a key, and the INSERT gives none.', $merge->into->getName()));
        }

        $values = [];

        foreach ($key as $i => $name) {
            $values[MySqlReturning::KEY . $i] = $set[$name];
        }

        $keys = self::literals(yield $this->compile($rows->select($values))->bind($this->bind));
        $count = yield from $this->insert($merge);
        $fields = self::fields($merge, $known, $key);
        $returned = [];

        foreach ($keys === [] ? [] : array_chunk($keys, MySqlReturning::PORTION) as $portion) {
            $returned = [...$returned, ...yield from $this->read($merge, new BooleanType(MySqlReturning::anyOf($fields, $portion)))];
        }

        $found = array_sum(array_map(static fn (array $part): int => count($part[1]), $returned));

        return $found === $count
            ? [$count, $returned]
            : throw self::refused(sprintf('What MERGE has inserted into "%s": %d rows are found by their key of %d inserted — it is kept otherwise than it is given.', $merge->into->getName(), $found, $count));
    }

    /**
     * @param list<string> $key
     *
     * @return list<Field>
     */
    private static function fields(MergeQuery $merge, Table $known, array $key): array
    {
        return array_map(static fn (string $n): Field => new Field($merge->into, $n, ($known->getColumns()[$n] ?? null)?->type->sqlType() ?? SqlType::Unknown), $key);
    }

    /**
     * @param list<Field> $fields
     *
     * @return array<string, AbstractType>
     */
    private static function keys(array $fields): array
    {
        $select = [];

        foreach ($fields as $i => $field) {
            $select[MySqlReturning::KEY . $i] = AbstractType::of($field);
        }

        return $select;
    }

    /** @return list<list<Literal>> */
    private static function literals(Answer $answer): array
    {
        return array_map(static fn (array $row): array => array_map(MySqlReturning::literal(...), array_values($row)), $answer->rows());
    }

    /**
     * The clauses that do something, each with the whole of its condition: none before it holds.
     *
     * @return list<array{MergeClause, ?BooleanType}>
     */
    private function clauses(MergeQuery $merge, MergeCase $case): array
    {
        $result = [];
        $before = null;

        foreach ($merge->getClauses() as $clause) {
            if ($clause->case !== $case) {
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

    /** @return Generator<int, CompiledQuery, Answer, int> */
    private function insert(MergeQuery $merge): Generator
    {
        $new = $this->new($merge);

        if ($new === null) {
            return 0;
        }

        $insert = $new[0]->insert($merge->into->copy(), $new[1]);

        foreach ($this->clauses($merge, MergeCase::NotMatched) as [$clause]) {
            // USER VALUE is refused by the writer, so it is not to be lost behind another
            $insert = $clause->overriding === null || $insert->getOverriding() === Overriding::User ? $insert : $insert->overriding($clause->overriding);
        }

        return (yield $this->compile($insert)->bind($this->bind))->count();
    }

    /** @return array{Rows, array<string, AbstractType>}|null the rows of the source to insert, and what of them; null — nothing is inserted */
    private function new(MergeQuery $merge): ?array
    {
        $clauses = $this->clauses($merge, MergeCase::NotMatched);

        if ($clauses === []) {
            return null;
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

        return [$rows, $set];
    }

    /**
     * The rows of USING and the conditions are read by several statements, and each has to see the same: three rows by
     * chance would be other three for the INSERT than for the UPDATE.
     */
    private function checkSame(MergeQuery $merge): void
    {
        $readings = $this->clauses($merge, MergeCase::NotMatched) === [] ? 0 : ($merge->getReturning() === [] ? 1 : 2);

        foreach ($this->clauses($merge, MergeCase::Matched) as [$clause]) {
            $readings += $clause->set === null ? 1 : 2; // which rows, and what of them
        }

        $readings += count($this->clauses($merge, MergeCase::NotMatchedBySource));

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

        // subqueries of the clauses read tables too
        $sources = [...$sources, ...self::within($merge->on)];

        foreach ($merge->getClauses() as $clause) {
            foreach ([...($clause->when === null ? [] : [$clause->when]), ...array_values($clause->set ?? [])] as $value) {
                $sources = [...$sources, ...self::within($value)];
            }
        }

        $itself = self::copies($merge->into, $sources);
        $changes = array_filter($merge->getClauses(), static fn (MergeClause $c): bool => !$c->nothing);

        if ($itself !== [] && count($changes) > 1) {
            throw self::refused(sprintf('MERGE into "%s" from itself by several clauses: the later would see what the first has done.', $merge->into->getName()));
        }

        return $itself !== [];
    }

    /** @return list<Source> what the subqueries of the value read */
    private static function within(AbstractType $value): array
    {
        return array_merge([], ...array_map(Walk::allSources(...), [...Walk::subqueries($value->expression), ...Walk::contexts($value->expression)]));
    }

    /**
     * @param list<Source> $sources
     *
     * @return array<int, Source> those that are the same table read once more
     */
    private static function copies(Table $table, array $sources): array
    {
        return array_filter($sources, static fn (Source $s): bool => $s instanceof Table && $s !== $table && $s->getName() === $table->getName() && $s->getSchema() === $table->getSchema());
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
