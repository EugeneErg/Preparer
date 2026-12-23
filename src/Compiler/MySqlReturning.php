<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use Closure;
use EugeneErg\Preparer\Compiler\Placement\Unwind;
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
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\BooleanType;
use PDO;
use PDOStatement;

/**
 * RETURNING, which MySQL has not: a few statements of one transaction in its place (docs/returning.md). The rows are
 * told by a key of the table, and those to be changed are locked when they are read, so nobody changes them in between.
 *
 * @internal
 */
final class MySqlReturning
{
    /** Rows of one statement: a prepared one takes 65535 parameters. */
    private const PORTION = 1000;

    /** A column of the key in what is read beside the user's own columns. */
    public const KEY = '__k';

    /**
     * @param Closure(CompiledQuery): PDOStatement $run
     * @param Closure(): int $lastId the number of the first row just inserted
     */
    public function __construct(private readonly MySqlCompiler $compiler, private readonly Database $database, private readonly Closure $run, private readonly Closure $lastId)
    {
    }

    /**
     * @param Table $known the table changed with its columns and keys
     *
     * @return list<array{PDOStatement, list<array<string, mixed>>, CompiledQuery}> what was read last: its rows, their types
     */
    public function rows(InsertQuery|ModifyingQuery $statement, Table $known): array
    {
        return $statement instanceof InsertQuery ? $this->inserted($statement, $known) : $this->modified($statement, $known);
    }

    // ---------------------------------------------------------------- UPDATE, DELETE

    /** @return list<array{PDOStatement, list<array<string, mixed>>, CompiledQuery}> */
    private function modified(ModifyingQuery $query, Table $known): array
    {
        $statement = (new Unwind())->statement($query);
        $modify = $statement->body;

        if (!$modify instanceof Plain\Modify) {
            throw new \LogicException('Not a change.');
        }

        $key = $this->keyOf($known, array_map('strval', array_keys($modify->set ?? [])));
        $own = static fn (Plain\Value ...$values): bool => array_filter($values, static fn (Plain\Value $v): bool => self::reads($v, $modify->target)) !== []
            || array_filter($statement->with, static fn (Plain\With $w): bool => $w->body !== null && self::reads($w->body, $modify->target) || $w->step !== null && self::reads($w->step, $modify->target)) !== [];

        if ($modify->set !== null && $own(...array_values($modify->returning))) {
            throw self::refused('RETURNING a value of a subquery over the table being updated: it is read here after the update, and would see the new rows.');
        }

        $columns = array_map(static fn (string $name): Plain\Column => new Plain\Column(self::field($modify->target, $known, $name), $modify->place, $name), $key);
        $keys = [];

        foreach ($columns as $i => $column) {
            $keys[self::KEY . $i] = $column;
        }

        $select = new Plain\Select();
        $select->list = [...($modify->set === null ? $modify->returning : []), ...$keys];
        $select->from = [new Plain\Join($modify->place, $modify->target)];
        [$select->where, $select->orderBy, $select->limit] = [$modify->where, $modify->orderBy, $modify->limit];
        $select->lock = [LockMode::Update, LockWait::Wait, [$modify->place]];
        $with = fn (Plain\Select|Plain\Modify $body): CompiledQuery => $this->database->write(new Plain\Statement($body, $statement->with, $statement->recursive, $statement->aliases, $statement->columns));

        $found = $this->read($with($select));
        $values = array_map(static fn (array $row): array => array_map(static fn (string $name): Literal => self::literal($row[$name] ?? null), array_keys($keys)), $found[1]);

        if ($values === []) {
            return [$found];
        }

        // each portion would see what the ones before it have changed
        $portions = $modify->set !== null && $own(...array_values($modify->set)) ? [$values] : array_chunk($values, self::PORTION);

        foreach ($portions as $portion) {
            ($this->run)($with(new Plain\Modify($modify->target, $modify->place, $modify->set, [self::among($columns, $portion)], [])));
        }

        if ($modify->set === null) {
            return [$found];
        }

        return array_map(function (array $portion) use ($modify, $columns, $with): array {
            $select = new Plain\Select();
            $select->list = $modify->returning;
            $select->from = [new Plain\Join($modify->place, $modify->target)];
            $select->where = [self::among($columns, $portion)];

            return $this->read($with($select));
        }, array_chunk($values, self::PORTION));
    }

    /**
     * @param list<string> $changed
     *
     * @return non-empty-list<string> a key whose values tell a row before the change and after it
     */
    private function keyOf(Table $known, array $changed): array
    {
        $columns = $known->getColumns();

        foreach ($known->getKeys() as $key) {
            if ($key !== [] && array_filter($key, static fn (string $n): bool => !isset($columns[$n]) || $columns[$n]->nullable && !$columns[$n]->primaryKey || !self::plain($columns[$n]->type->sqlType()) || in_array($n, $changed, true)) === []) {
                return $key;
            }
        }

        throw self::refused(sprintf('RETURNING of "%s": its rows are found again by a key, and it has none%s.', $known->getName(), $changed === [] ? '' : ' that is not changed here'));
    }

    // ---------------------------------------------------------------- INSERT

    /** @return list<array{PDOStatement, list<array<string, mixed>>, CompiledQuery}> */
    private function inserted(InsertQuery $query, Table $known): array
    {
        $statement = (new Unwind())->statement($query);
        $insert = $statement->body;

        if (!$insert instanceof Plain\Insert) {
            throw new \LogicException('Not an insert.');
        }

        $conflict = $insert->conflict;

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

        $change = $this->compiler->compile($query->withoutReturning());

        if ($key === null) {
            return $this->numbered($query, $insert, $known, $change);
        }

        if ($insert->rows instanceof Plain\Select) {
            $rows = $this->selected($insert->rows, $statement, $key);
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

                foreach ($this->read($this->compiler->compile((new SelectQuery())->from($query->into)->where(new BooleanType(self::anyOf($fields, $portion)))->select($select)->lock()))[1] as $row) {
                    $before[] = array_map(static fn (mixed $v): Literal => self::literal($v), array_values($row));
                }
            }
        }

        ($this->run)($change);

        $found = array_map(function (array $portion) use ($query, $fields, $before): array {
            $select = (new SelectQuery())->from($query->into)->where(new BooleanType(self::anyOf($fields, $portion)))->select($query->getReturning());

            return $this->read($this->compiler->compile($before === [] ? $select : $select->where(new BooleanType(new Not(self::anyOf($fields, $before))))));
        }, array_chunk($rows, self::PORTION));

        return $conflict !== null && $conflict->set === null ? $found : self::all($found, count($rows), $known);
    }

    /**
     * Numbered by AUTO_INCREMENT: a statement whose rows are counted beforehand takes its numbers one after another, and
     * the first of them is known.
     *
     * @return list<array{PDOStatement, list<array<string, mixed>>, CompiledQuery}>
     */
    private function numbered(InsertQuery $query, Plain\Insert $insert, Table $known, CompiledQuery $change): array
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

        ($this->run)($change);
        $first = ($this->lastId)();
        $step = ($this->run)(new CompiledQuery('SELECT @@auto_increment_increment'))->fetchColumn();
        $step = is_numeric($step) ? (int) $step : 1;
        $rows = array_map(static fn (int $i): array => [new Literal($first + $i * $step)], array_keys($insert->rows));
        $field = self::field($query->into, $known, (string) $numbered);

        return self::all(array_map(fn (array $portion): array => $this->read($this->compiler->compile(
            (new SelectQuery())->from($query->into)->where(new BooleanType(self::anyOf([$field], $portion)))->select($query->getReturning())->orderBy(\EugeneErg\Preparer\Type\AbstractType::of($field)),
        )), array_chunk($rows, self::PORTION)), count($rows), $known);
    }

    /**
     * Every row inserted is found: a value may be kept otherwise than it is given, 1.234 as 1.23.
     *
     * @param list<array{PDOStatement, list<array<string, mixed>>, CompiledQuery}> $found
     *
     * @return list<array{PDOStatement, list<array<string, mixed>>, CompiledQuery}>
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
     * @return list<list<Expression>>
     */
    private function selected(Plain\Select $rows, Plain\Statement $statement, array $key): array
    {
        if ($rows->differs || array_filter($rows->from, static fn (Plain\Join $j): bool => !$j->source instanceof Table) !== []) {
            throw self::refused('RETURNING of INSERT … SELECT is for rows read from tables, each time the same: which ones a subquery gives may change between two readings.');
        }

        $select = clone $rows;
        $select->lock ??= $rows->from === [] ? null : [LockMode::Share, LockWait::Wait, []];

        return array_map(
            static fn (array $row): array => array_map(static fn (string $n): Literal => self::literal($row[$n] ?? null), $key),
            $this->read($this->database->write(new Plain\Statement($select, $statement->with, $statement->recursive, $statement->aliases, [])))[1],
        );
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

    /** @return array{PDOStatement, list<array<string, mixed>>, CompiledQuery} */
    private function read(CompiledQuery $query): array
    {
        $result = ($this->run)($query);
        /** @var list<array<string, mixed>> $rows */
        $rows = $result->fetchAll(PDO::FETCH_ASSOC);

        return [$result, $rows, $query];
    }

    /**
     * @param list<Field> $fields
     * @param non-empty-list<list<Expression>> $rows
     */
    private static function anyOf(array $fields, array $rows): FunctionCall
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

    private static function literal(mixed $value): Literal
    {
        return new Literal(is_int($value) ? $value : (is_scalar($value) ? (string) $value : throw self::refused('A key that is NULL.')));
    }

    /** Read as a text and compared with it, it is the same value. */
    private static function plain(SqlType $type): bool
    {
        return in_array($type, [SqlType::Integer, SqlType::Numeric, SqlType::String, SqlType::DateTime], true);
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
