<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Query\SelectQuery;
use Closure;
use EugeneErg\Preparer\Compiler\Placement\OldRow;
use EugeneErg\Preparer\Compiler\Placement\Unwind;
use EugeneErg\Preparer\Compiler\Planning\AnswerBeside;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\DefaultValue;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\AllOf;
use EugeneErg\Preparer\Expression\Function\AnyOf;
use EugeneErg\Preparer\Expression\Function\ColumnValue;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\FunctionCall;
use EugeneErg\Preparer\Expression\Function\In;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Plan\Answer;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\BooleanType;
use Generator;
use WeakMap;

/**
 * RETURNING, which MySQL has not: a few statements of one transaction in its place (docs/returning.md). The rows are
 * told by a key of the table, and those to be changed are locked when they are read, so nobody changes them in between.
 *
 * @internal
 */
final class MySqlReturning
{
    /** Rows of one statement: a prepared one takes 65535 parameters. */
    public const PORTION = 1000;

    /** A column of the key in what is read beside the user's own columns. */
    public const KEY = '__k';

    /** @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind */
    public function __construct(private readonly Database $database, private readonly array $bind)
    {
        $this->made = new WeakMap();
    }

    /** @var WeakMap<InsertQuery|ModifyingQuery, Plain\Select> changes of WITH that are made: what reads their rows */
    private readonly WeakMap $made;

    /** @var list<Closure(): Generator<int, CompiledQuery, Answer, mixed>> deletes put off until the statement has read the rows */
    private array $after = [];

    /**
     * WITH d AS (DELETE … RETURNING …) of a statement: its changes made one after another, their rows held for it. A
     * DELETE waits for finish(): its rows are read by the statement itself.
     *
     * In PostgreSQL all of them see the tables as they were before the statement. Where here one would see what another
     * has done, it is refused.
     *
     * @param Closure(InsertQuery|ModifyingQuery): Generator<int, CompiledQuery, Answer, Table> $known the table changed with its columns and keys
     *
     * @return Generator<int, CompiledQuery, Answer, void>
     */
    public function begin(Statement $statement, Closure $known): Generator
    {
        $plain = (new Unwind())->statement($statement);
        $changes = array_values(array_filter($plain->with, static fn (Plain\With $w): bool => $w->change !== null));
        $this->checkApart($plain, $changes);

        foreach ($changes as $entry) {
            $change = $entry->written;

            if ($change === null || $change instanceof MergeQuery) {
                throw new \LogicException('A change not known.');
            }

            $table = yield from $known($change);
            $this->made[$change] = yield from ($change instanceof InsertQuery ? $this->insertedRows($change, $table) : $this->modifiedRows($change, $table));
        }
    }

    /** @return Generator<int, CompiledQuery, Answer, void> */
    public function finish(): Generator
    {
        foreach ($this->after as $change) {
            yield from $change();
        }

        $this->after = [];
    }

    /** @param Table|null $inserted into it the rows read were inserted: they were nothing before */
    public function compile(Statement $statement, ?Table $inserted = null): CompiledQuery
    {
        return $this->database->write($this->unwind($inserted)->statement($statement));
    }

    private function unwind(?Table $inserted): Unwind
    {
        return new Unwind($this->made, $inserted === null ? null : [$inserted, OldRow::None]);
    }

    /** @param list<Plain\With> $changes */
    private function checkApart(Plain\Statement $statement, array $changes): void
    {
        foreach ($changes as $entry) {
            if ($entry->change instanceof Plain\Merge) {
                throw self::refused('MERGE in WITH: it is several statements here. Run it by itself and take its rows, then the other query, in one transaction.');
            }
        }

        $name = static fn (Table $t): string => $t->getSchema() . '.' . $t->getName();
        $target = static fn (Plain\Insert|Plain\Modify|Plain\Merge $c): Table => $c instanceof Plain\Modify ? $c->target : $c->into;
        $body = $statement->body;
        $own = match (true) {
            $body instanceof Plain\Several => $body->changes,
            $body instanceof Plain\Insert, $body instanceof Plain\Modify => [$body],
            default => [],
        };
        $changed = array_fill_keys(array_map(static fn (Plain\Insert|Plain\Modify $c): string => $name($target($c)), $own), true);

        foreach ($changes as $entry) {
            $of = $target($entry->change ?? throw new \LogicException('Not a change.'));

            if (isset($changed[$name($of)])) {
                throw self::refused(sprintf('Two changes of "%s" in one statement: each would have to see it as it was before the other.', $of->getName()));
            }

            $changed[$name($of)] = true;
        }

        // an INSERT or UPDATE of WITH is made before the others read; a DELETE after them all
        foreach ($changes as $i => $entry) {
            if ($entry->change instanceof Plain\Modify && $entry->change->set === null || $entry->change === null) {
                continue;
            }

            $read = [...($body instanceof Plain\Merge || $body instanceof Plain\SetVariable || $body instanceof Plain\Notify || $body instanceof Plain\Call || $body instanceof Plain\Inputs ? [] : Plain\Reading::ofBody($body)), ...array_merge([], ...array_map(static fn (Plain\With $w): array => $w->change === null
                ? [...Plain\Reading::tables($w->body), ...Plain\Reading::tables($w->step)]
                : [], $statement->with))];

            foreach ($changes as $j => $other) {
                $change = $other->change;
                array_push($read, ...($j > $i && $change !== null ? Plain\Reading::ofBody($change) : []));
                array_push($read, ...($j < $i && $change instanceof Plain\Modify && $change->set === null ? array_merge([], ...array_map(Plain\Reading::tables(...), array_values($change->returning))) : []));
            }

            $of = $target($entry->change);

            if (in_array($name($of), array_map($name, $read), true)) {
                throw self::refused(sprintf('"%s" is changed in WITH and read beside it: it would be read as it is after the change, not before.', $of->getName()));
            }
        }
    }

    /**
     * @param Table $known the table changed with its columns and keys
     *
     * @return Generator<int, CompiledQuery, Answer, list<array{Answer, list<array<string, mixed>>, CompiledQuery}>> what was read last: its rows, their types
     */
    public function rows(InsertQuery|ModifyingQuery $statement, Table $known): Generator
    {
        if ($statement instanceof ModifyingQuery) {
            return yield from $this->modified($statement, $known);
        }

        [$fields, $rows, $before, $exact] = yield from $this->inserted($statement, $known);

        return yield from $this->found($statement, $fields, $rows, $before, $exact ? $known : null);
    }

    /**
     * One row, and nothing is asked of it but the number the database gives it: MySQL says it with its answer to the
     * INSERT, so neither a transaction nor a reading is needed.
     *
     * @param Table $known the table with its columns
     */
    public static function onlyNumber(InsertQuery $query, Table $known): bool
    {
        if ($query->source !== null || $query->getOnConflict() !== null || $query->getReturning() === []) {
            return false;
        }

        foreach ($query->getReturning() as $value) {
            $field = $value->expression;

            if (!$field instanceof Field || $field->source !== $query->into || !($known->getColumns()[$field->name] ?? null)?->identity) {
                return false;
            }

            $given = ($query->getSet()[$field->name] ?? null)?->expression;

            if ($given !== null && !$given instanceof DefaultValue && !($given instanceof Literal && $given->value === null)) {
                return false;
            }
        }

        // a query in a value may read a change of WITH
        return array_filter($query->getSet(), static fn (\EugeneErg\Preparer\Type\AbstractType $v): bool => Walk::subqueries($v->expression) !== []) === [];
    }

    // ---------------------------------------------------------------- UPDATE, DELETE

    /** @return Generator<int, CompiledQuery, Answer, list<array{Answer, list<array<string, mixed>>, CompiledQuery}>> */
    private function modified(ModifyingQuery $query, Table $known): Generator
    {
        [$modify, $columns, $values, $with, $portions, $found] = yield from $this->locked($query, $known, true);
        $was = array_keys(self::old($modify->returning));

        foreach ($values === [] ? [] : $portions as $portion) {
            yield $with(new Plain\Modify($modify->target, $modify->place, $modify->set, [self::among($columns, $portion)], []))->bind($this->bind);
        }

        // all that is returned was read before the change
        if ($values === [] || $modify->set === null || count($was) === count($modify->returning)) {
            return [$found];
        }

        $keys = $was === [] ? [] : array_combine(array_map(static fn (int $i): string => self::KEY . $i, array_keys($columns)), $columns);
        $of = static fn (array $row): string => serialize(array_map(static fn (string $k): string => self::text($row[$k] ?? null), array_keys($keys)));
        $before = $was === [] ? [] : array_column(array_map(static fn (array $row): array => [$of($row), array_intersect_key($row, array_flip($was))], $found[1]), 1, 0);
        $after = new Plain\Modify($modify->target, $modify->place, $modify->set, [], [...array_diff_key($modify->returning, array_flip($was)), ...$keys]);
        $rows = [];

        foreach (array_chunk($values, self::PORTION) as $portion) {
            [$answer, $now, $statement] = yield from $this->read($with(self::rowsOf($after, $columns, $portion)));
            $rows[] = $was === [] ? [$answer, $now, $statement] : [new AnswerBeside($answer, $found[0]), array_map(static fn (array $row): array => array_replace(
                array_fill_keys(array_keys($modify->returning), null), // in the order asked for
                $row,
                $before[$of($row)] ?? throw new \LogicException('A row of another key.'),
            ), $now), $statement];
        }

        return $rows;
    }

    /**
     * @param array<string, Plain\Value> $returning
     *
     * @return array<string, Plain\Value> those with something of the row before the change
     */
    private static function old(array $returning): array
    {
        return array_filter($returning, static fn (Plain\Value $v): bool => Plain\Reading::old($v) !== []);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : throw self::refused('A key that is NULL.');
    }

    /**
     * The same of WITH: what reads the rows. An UPDATE is made now, a DELETE when they are read.
     *
     * @return Generator<int, CompiledQuery, Answer, Plain\Select>
     */
    private function modifiedRows(ModifyingQuery $query, Table $known): Generator
    {
        [$modify, $columns, $values, $with, $portions] = yield from $this->locked($query, $known, false);
        self::checkCount(count($values) * count($columns));
        $change = function () use ($modify, $columns, $values, $with, $portions): Generator {
            foreach ($values === [] ? [] : $portions as $portion) {
                yield $with(new Plain\Modify($modify->target, $modify->place, $modify->set, [self::among($columns, $portion)], []))->bind($this->bind);
            }
        };

        if ($modify->set === null) {
            $this->after[] = $change;
        } else {
            yield from $change();
        }

        return self::rowsOf($modify, $columns, $values);
    }

    /**
     * @param list<Plain\Column> $columns
     * @param list<list<Literal>> $values of the key
     */
    private static function rowsOf(Plain\Modify $modify, array $columns, array $values): Plain\Select
    {
        $select = new Plain\Select();
        $select->list = $modify->returning;
        $select->from = [new Plain\Join($modify->place, $modify->target)];
        $select->where = [$values === [] ? new Plain\Constant(new Literal(false)) : self::among($columns, $values)];

        return $select;
    }

    /** One statement takes 65535 parameters, and the rows of WITH are read by one. */
    private static function checkCount(int $values): void
    {
        if ($values > 60000) {
            throw self::refused(sprintf('%d rows of a change in WITH are too many for one statement of MySQL: take them by portions, DELETE … ORDER BY id LIMIT 10000.', $values));
        }
    }

    /**
     * The rows to be changed, found and locked.
     *
     * @param bool $returned with what a DELETE returns, not the key alone
     *
     * @return Generator<int, CompiledQuery, Answer, array{Plain\Modify, list<Plain\Column>, list<list<Literal>>, Closure(Plain\Select|Plain\Modify): CompiledQuery, list<non-empty-list<list<Literal>>>, array{Answer, list<array<string, mixed>>, CompiledQuery}}>
     */
    private function locked(ModifyingQuery $query, Table $known, bool $returned): Generator
    {
        $statement = (new Unwind($this->made))->statement($query);
        $modify = $statement->body;

        if (!$modify instanceof Plain\Modify) {
            throw new \LogicException('Not a change.');
        }

        $key = self::keyOf($known, array_map('strval', array_keys($modify->set ?? [])));
        $own = static fn (Plain\Value ...$values): bool => array_filter($values, static fn (Plain\Value $v): bool => self::reads($v, $modify->target)) !== []
            || array_filter($statement->with, static fn (Plain\With $w): bool => $w->body !== null && self::reads($w->body, $modify->target) || $w->step !== null && self::reads($w->step, $modify->target)) !== [];

        if ($modify->set !== null && $own(...array_values($modify->returning))) {
            throw self::refused('RETURNING a value of a subquery over the table being updated: it is read here after the update, and would see the new rows.');
        }

        $was = self::old($modify->returning);
        $first = $modify; // read before the change
        $readBy = $statement;

        if ($was !== []) {
            $changed = [...array_map('strval', array_keys($modify->set ?? [])), ...array_map('strval', array_keys(array_filter($known->getColumns(), static fn (\EugeneErg\Preparer\Schema\Column $c): bool => $c->generated !== null)))];

            foreach ($was as $name => $value) {
                if (array_intersect(Plain\Reading::columns($value, $modify->place), $changed) !== []) {
                    throw self::refused(sprintf('"%s" is made of what a row was and of what it is now: MySQL reads them by two queries. Return both and count in PHP.', $name));
                }
            }

            if (!$returned) {
                throw self::refused('What a row was before an UPDATE in WITH: when its rows are read, it is changed already.');
            }

            // the same with the row read in place of the old one
            $readBy = (new Unwind($this->made, [$query->target, OldRow::Read]))->statement($query);
            $first = $readBy->body instanceof Plain\Modify ? $readBy->body : throw new \LogicException('Not a change.');
        }

        $columnsAt = static fn (Plain\Place $place): array => array_map(static fn (string $name): Plain\Column => new Plain\Column(self::field($modify->target, $known, $name), $place, $name), $key);
        $columns = $columnsAt($modify->place);
        $keys = [];

        foreach ($columnsAt($first->place) as $i => $column) {
            $keys[self::KEY . $i] = $column;
        }

        $select = new Plain\Select();
        $select->list = [...($returned && $modify->set === null ? $modify->returning : array_intersect_key($first->returning, $was)), ...$keys];
        $select->from = [new Plain\Join($first->place, $first->target)];
        [$select->where, $select->orderBy, $select->limit] = [$first->where, $first->orderBy, $first->limit];
        $select->lock = [LockMode::Update, LockWait::Wait, [$first->place]];
        $with = fn (Plain\Select|Plain\Modify $body): CompiledQuery => $this->database->write(new Plain\Statement($body, $statement->with, $statement->recursive, $statement->aliases, $statement->columns));

        $found = yield from $this->read($this->database->write(new Plain\Statement($select, $readBy->with, $readBy->recursive, $readBy->aliases, $statement->columns)));
        $values = array_map(static fn (array $row): array => array_map(static fn (string $name): Literal => self::literal($row[$name] ?? null), array_keys($keys)), $found[1]);

        // each portion would see what the ones before it have changed
        $portions = $modify->set !== null && $own(...array_values($modify->set)) && $values !== [] ? [$values] : array_chunk($values, self::PORTION);

        if (!$returned && $statement->with !== []) {
            throw self::refused('A change in WITH that has a WITH of its own, or reads one query twice.');
        }

        return [$modify, $columns, $values, $with, $portions, $found];
    }

    /**
     * @param list<string> $changed
     *
     * @return non-empty-list<string> a key whose values tell a row before the change and after it
     */
    public static function keyOf(Table $known, array $changed, string $what = 'RETURNING of'): array
    {
        $columns = $known->getColumns();

        foreach ($known->getKeys() as $key) {
            if ($key !== [] && array_filter($key, static fn (string $n): bool => !isset($columns[$n]) || $columns[$n]->nullable && !$columns[$n]->primaryKey || !self::plain($columns[$n]->type->sqlType()) || in_array($n, $changed, true)) === []) {
                return $key;
            }
        }

        throw self::refused(sprintf('%s "%s": its rows are found again by a key, and it has none%s.', $what, $known->getName(), $changed === [] ? '' : ' that is not changed here'));
    }

    // ---------------------------------------------------------------- INSERT

    /**
     * The same of WITH: what reads the rows inserted.
     *
     * @return Generator<int, CompiledQuery, Answer, Plain\Select>
     */
    private function insertedRows(InsertQuery $query, Table $known): Generator
    {
        [$fields, $rows, $before, $exact] = yield from $this->inserted($query, $known);
        self::checkCount((count($rows) + count($before)) * count($fields));

        if ($exact) {
            yield from $this->found($query, $fields, $rows, $before, $known); // every one of them
        }

        $plain = $this->unwind($query->into)->statement(new SelectQuery($query->getReturning(), $this->reading($query, $fields, $rows, $before)));

        return $plain->body instanceof Plain\Select && $plain->with === [] ? $plain->body : throw self::refused('A change in WITH that returns values of a WITH of its own.');
    }

    /**
     * @param list<Field> $fields
     * @param list<list<Expression>> $rows
     * @param list<list<Literal>> $before
     */
    private function reading(InsertQuery $query, array $fields, array $rows, array $before): Rows
    {
        $made = (new Rows())->from($query->into)
            ->where(new BooleanType($rows === [] ? new Literal(false) : self::anyOf($fields, $rows)));

        return $before === [] ? $made : $made->where(new BooleanType(new Not(self::anyOf($fields, $before))));
    }

    /**
     * @param list<Field> $fields
     * @param list<list<Expression>> $rows
     * @param list<list<Literal>> $before
     * @param Table|null $all of this table every row is to be found
     *
     * @return Generator<int, CompiledQuery, Answer, list<array{Answer, list<array<string, mixed>>, CompiledQuery}>>
     */
    private function found(InsertQuery $query, array $fields, array $rows, array $before, ?Table $all): Generator
    {
        $order = \EugeneErg\Preparer\Type\AbstractType::of($fields[0]);
        $found = [];

        foreach (array_chunk($rows, self::PORTION) as $portion) {
            $reading = $this->reading($query, $fields, $portion, $before);
            $found[] = yield from $this->read($this->compile(new SelectQuery($query->getReturning(), count($fields) === 1 ? $reading->orderBy($order) : $reading), $query->into));
        }

        return $all === null ? $found : self::all($found, count($rows), $all);
    }

    /**
     * Inserts, and says how to find the rows: a key, its values, those that were there before, whether each is to be found.
     *
     * @return Generator<int, CompiledQuery, Answer, array{list<Field>, list<list<Expression>>, list<list<Literal>>, bool}>
     */
    private function inserted(InsertQuery $query, Table $known): Generator
    {
        $statement = (new Unwind($this->made))->statement($query);
        $insert = $statement->body;

        if (!$insert instanceof Plain\Insert) {
            throw new \LogicException('Not an insert.');
        }

        $conflict = $insert->conflict;

        if (self::old($insert->returning) !== []) {
            throw self::refused('What a row was before an upsert: MySQL does not say whether it was there, and another may put it in between a look and the upsert.');
        }

        if ($conflict?->where !== null) {
            throw self::refused('RETURNING of an upsert with a condition: which rows it updated is not known afterwards.');
        }

        $key = null;
        // those not inserted are not told from those not found: only values that are stored as they are given
        $types = $conflict !== null && $conflict->set === null ? [SqlType::Integer, SqlType::String] : [SqlType::Integer, SqlType::String, SqlType::Numeric, SqlType::DateTime];

        foreach ($known->getKeys() as $names) {
            if (array_filter($names, static fn (string $n): bool => !in_array(($known->getColumns()[$n] ?? null)?->type->sqlType(), $types, true)) !== []) {
                continue;
            }

            $given = array_diff($names, $insert->columns) === [] && ($conflict === null || $conflict->columns === [] || array_diff($names, $conflict->columns) === [] && array_diff($conflict->columns, $names) === []);

            if ($names !== [] && $given && ($insert->rows instanceof Plain\Select || self::fixed($insert, $names))) {
                $key = $names;
                break;
            }
        }

        if ($key !== null && array_intersect($key, array_map('strval', array_keys($conflict->set ?? []))) !== []) {
            throw self::refused('RETURNING of an upsert that changes its key.');
        }

        $change = $this->compile($query->returning([]));

        if ($key === null) {
            return yield from $this->numbered($query, $insert, $known, $change);
        }

        if ($insert->rows instanceof Plain\Select) {
            $rows = yield from $this->selected($insert->rows, $statement, $key);
        } else {
            $places = array_map(static fn (string $n): int => (int) array_search($n, $insert->columns, true), $key);
            $rows = array_map(static fn (array $row): array => array_map(static fn (int $i): Expression => self::given($row[$i])->of, $places), $insert->rows);
        }

        $fields = array_map(static fn (string $n): Field => self::field($query->into, $known, $n), $key);
        $before = [];

        // those that were there are not inserted: compared by the database, as its collation says
        if ($conflict !== null && $conflict->set === null) {
            foreach (array_chunk($rows, self::PORTION) as $portion) {
                $select = [];

                foreach ($fields as $i => $field) {
                    $select[self::KEY . $i] = \EugeneErg\Preparer\Type\AbstractType::of($field);
                }

                [, $there] = yield from $this->read($this->compile(new SelectQuery($select, (new Rows())->from($query->into)->where(new BooleanType(self::anyOf($fields, $portion)))->lock())));

                foreach ($there as $row) {
                    $before[] = array_map(static fn (mixed $v): Literal => self::literal($v), array_values($row));
                }
            }
        }

        yield $change->bind($this->bind);

        return [$fields, $rows, $before, $conflict === null || $conflict->set !== null];
    }

    /**
     * Numbered by AUTO_INCREMENT: a statement whose rows are counted beforehand takes its numbers one after another, and
     * the first of them is known.
     *
     * @return Generator<int, CompiledQuery, Answer, array{list<Field>, list<list<Expression>>, list<list<Literal>>, bool}>
     */
    private function numbered(InsertQuery $query, Plain\Insert $insert, Table $known, CompiledQuery $change): Generator
    {
        $numbered = array_keys(array_filter($known->getColumns(), static fn (\EugeneErg\Preparer\Schema\Column $c): bool => $c->identity))[0] ?? null;
        $place = $numbered === null ? false : array_search((string) $numbered, $insert->columns, true);
        $own = $insert->rows instanceof Plain\Select ? [] : array_filter($insert->rows, static fn (array $row): bool => $place !== false && !self::absent($row[$place]));

        if ($numbered === null || $own !== [] || $insert->conflict !== null || $insert->rows instanceof Plain\Select) {
            throw self::refused(match (true) {
                $insert->conflict !== null => sprintf('RETURNING of an upsert into "%s": the key of its conflict is not given with the rows.', $known->getName()),
                $insert->rows instanceof Plain\Select => 'RETURNING of INSERT … SELECT without a key in its list: the numbers its rows take are not known.',
                default => sprintf('RETURNING of an insert into "%s": the rows are found again by a key, and it is neither given as values nor numbered by the database.', $known->getName()),
            });
        }

        $answer = yield $change->bind($this->bind);
        $first = $answer->lastId();
        $step = (yield new CompiledQuery('SELECT @@auto_increment_increment AS step'))->rows()[0]['step'] ?? null;
        $step = is_numeric($step) ? (int) $step : 1;
        $rows = array_map(static fn (int $i): array => [new Literal($first + $i * $step)], array_keys($insert->rows));

        return [[self::field($query->into, $known, (string) $numbered)], $rows, [], true];
    }

    /**
     * Every row inserted is found: a value may be kept otherwise than it is given, 1.234 as 1.23.
     *
     * @param list<array{Answer, list<array<string, mixed>>, CompiledQuery}> $found
     *
     * @return list<array{Answer, list<array<string, mixed>>, CompiledQuery}>
     */
    private static function all(array $found, int $count, Table $known): array
    {
        $rows = array_sum(array_map(static fn (array $part): int => count($part[1]), $found));

        return $rows === $count
            ? $found
            : throw self::refused(sprintf('RETURNING of an insert into "%s": %d rows are found by their key of %d inserted — it is kept otherwise than it is given. Nothing is inserted.', $known->getName(), $rows, $count));
    }

    /**
     * The keys that INSERT … SELECT will put in: its rows read first, and held.
     *
     * @param list<string> $key
     *
     * @return Generator<int, CompiledQuery, Answer, list<list<Expression>>>
     */
    private function selected(Plain\Select $rows, Plain\Statement $statement, array $key): Generator
    {
        // the rows of a change of WITH are held, too
        $made = array_map(static fn (Plain\Select $s): int => spl_object_id($s), iterator_to_array($this->made, false));

        if ($rows->differs || array_filter($rows->from, static fn (Plain\Join $j): bool => !$j->source instanceof Table && !in_array(spl_object_id($j->source), $made, true)) !== []) {
            throw self::refused('RETURNING of INSERT … SELECT is for rows read from tables, each time the same: which ones a subquery gives may change between two readings.');
        }

        $select = clone $rows;
        $select->lock ??= $rows->from === [] ? null : [LockMode::Share, LockWait::Wait, []];

        [, $found] = yield from $this->read($this->database->write(new Plain\Statement($select, $statement->with, $statement->recursive, $statement->aliases, [])));

        return array_map(static fn (array $row): array => array_map(static fn (string $n): Literal => self::literal($row[$n] ?? null), $key), $found);
    }

    /** @param list<string> $names every row says these as values known now */
    private static function fixed(Plain\Insert $insert, array $names): bool
    {
        foreach ($insert->rows instanceof Plain\Select ? [] : $insert->rows as $row) {
            foreach ($names as $name) {
                $value = self::given($row[(int) array_search($name, $insert->columns, true)]);

                if (!$value instanceof Plain\Constant || !$value->of instanceof Literal && !$value->of instanceof Param || self::absent($value)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** A value put into its column: the value itself. */
    private static function given(Plain\Value $value): Plain\Value
    {
        return $value instanceof Plain\Applied && $value->call instanceof ColumnValue ? $value->arguments[0] : $value;
    }

    private static function absent(Plain\Value $value): bool
    {
        $value = self::given($value);

        return $value->of instanceof DefaultValue || $value->of instanceof Literal && $value->of->value === null;
    }

    // ---------------------------------------------------------------- both

    /** @return Generator<int, CompiledQuery, Answer, array{Answer, list<array<string, mixed>>, CompiledQuery}> */
    private function read(CompiledQuery $query): Generator
    {
        $answer = yield $query->bind($this->bind);

        return [$answer, $answer->rows(), $query];
    }

    /**
     * @param list<Field> $fields
     * @param non-empty-list<list<Expression>> $rows
     */
    public static function anyOf(array $fields, array $rows): FunctionCall
    {
        if (count($fields) === 1) {
            return new In($fields[0], ...array_map(static fn (array $row): Expression => $row[0], $rows));
        }

        return new AnyOf(...array_map(static fn (array $row): AllOf => new AllOf(...array_map(static fn (Field $f, Expression $v): Equals => new Equals($f, $v), $fields, $row)), $rows));
    }

    /**
     * The same of an ordinary query.
     *
     * @param list<Plain\Column> $columns
     * @param non-empty-list<list<Literal>> $rows
     */
    private static function among(array $columns, array $rows): Plain\Value
    {
        $apply = static fn (FunctionCall $call, array $arguments): Plain\Applied => new Plain\Applied($call, array_values($arguments));
        $constants = static fn (array $row): array => array_map(static fn (Literal $v): Plain\Constant => new Plain\Constant($v), $row);

        if (count($columns) === 1) {
            $values = array_map(static fn (array $row): Literal => $row[0], $rows);

            return $apply(new In($columns[0]->of, ...$values), [$columns[0], ...$constants($values)]);
        }

        $each = array_map(static function (array $row) use ($columns, $apply): Plain\Applied {
            $equals = array_map(static fn (Plain\Column $c, Literal $v): Plain\Applied => $apply(new Equals($c->of, $v), [$c, new Plain\Constant($v)]), $columns, $row);

            return $apply(new AllOf(...array_map(static fn (Plain\Applied $e): Expression => $e->of, $equals)), $equals);
        }, $rows);

        return count($each) === 1 ? $each[0] : $apply(new AnyOf(...array_map(static fn (Plain\Applied $e): Expression => $e->of, $each)), $each);
    }

    private static function field(Table $table, Table $known, string $name): Field
    {
        return new Field($table, $name, ($known->getColumns()[$name] ?? null)?->type->sqlType() ?? SqlType::Unknown);
    }

    public static function literal(mixed $value): Literal
    {
        return new Literal(is_int($value) ? $value : (is_scalar($value) ? (string) $value : throw self::refused('A key that is NULL.')));
    }

    /** Read as a text and compared with it, it is the same value. */
    private static function plain(SqlType $type): bool
    {
        return in_array($type, [SqlType::Integer, SqlType::Numeric, SqlType::String, SqlType::DateTime, SqlType::Time], true);
    }

    private static function reads(Plain\Value|Plain\Select $in, Table $table): bool
    {
        return array_filter(Plain\Reading::tables($in), static fn (Table $t): bool => $t->getName() === $table->getName() && $t->getSchema() === $table->getSchema()) !== [];
    }

    private static function refused(string $why): PlacementException
    {
        return new PlacementException(PlacementError::ReturningNotSupported, $why);
    }
}
