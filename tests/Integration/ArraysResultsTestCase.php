<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Connection;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Selection;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Arrays of the standard mean the same in both databases (docs/arrays.md): PostgreSQL's own T[], a JSON
 * array in MySQL. Each value is checked against what the standard says it is.
 */
abstract class ArraysResultsTestCase extends TestCase
{
    private ?Connection $db = null;

    private ?PDO $pdo = null;

    abstract protected static function connect(): ?PDO;

    abstract protected static function prepare(PDO $pdo): void;

    protected function setUp(): void
    {
        $pdo = static::connect();

        if ($pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        static::prepare($pdo);
        $this->db = new Connection($pdo);
        $this->pdo = $pdo;
        $t = self::table();
        $this->db->execute(new DropTable([$t], ifExists: true));
        $this->db->execute(new CreateTable($t));
        $this->db->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'tags' => ['a', 'b c', null, 'D"e'], 'nums' => [1, '12345678901234567890123.45', null], 'flags' => [true, false, null]],
            ['id' => 2, 'tags' => [], 'nums' => null, 'flags' => []],
        )));
    }

    /**
     * @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, tags: Column<\EugeneErg\Preparer\Type\ArrayType<\EugeneErg\Preparer\Type\StringType>>,
     *     nums: Column<\EugeneErg\Preparer\Type\ArrayType<\EugeneErg\Preparer\Type\NumericType>>, flags: Column<\EugeneErg\Preparer\Type\ArrayType<\EugeneErg\Preparer\Type\BooleanType>>}>
     */
    private static function table(): Table
    {
        return new Table('a_rows', columns: [
            'id' => Column::integer()->primaryKey(),
            'tags' => Column::array(Column::varchar(20), max: 5)->nullable(),
            'nums' => Column::array(Column::decimal(30, 2))->nullable(),
            'flags' => Column::array(Column::boolean())->nullable(),
        ]);
    }

    private function db(): Connection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }

    #[TestDox('Stored and read back as PHP lists: NULL elements, quotes, empty arrays; decimals to the last digit')]
    public function testStored(): void
    {
        $t = self::table();

        self::assertSame([
            ['tags' => ['a', 'b c', null, 'D"e'], 'nums' => ['1.00', '12345678901234567890123.45', null], 'flags' => [true, false, null]],
            ['tags' => [], 'nums' => null, 'flags' => []],
        ], $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->id)->select(['tags' => $t->tags, 'nums' => $t->nums, 'flags' => $t->flags])));
    }

    #[TestDox('The standard\'s operations: a[i] from 1, CARDINALITY, ARRAY_MAX_CARDINALITY, TRIM_ARRAY, ||, CAST, = with NULL where a NULL decides; has, contains, overlaps as IN')]
    public function testOperations(): void
    {
        $t = self::table();
        $row = $this->db()->fetchAll((new SelectQuery())->from($t)->where($t->id->equals(1))->select([
            'second' => $t->tags->at(2), 'count' => $t->tags->count(), 'max' => $t->tags->maxCount(), 'trim' => $t->tags->trim(2),
            'concat' => $t->tags->concat(['z']), 'number' => $t->nums->at(2), 'cast' => $t->flags->cast(ColumnType::text()),
            'has' => $t->tags->has('b c'), 'has not' => $t->tags->has('zz'), 'equal' => $t->flags->equals([true, false, null]),
            'unequal' => $t->flags->equals([false, false, null]), 'shorter' => $t->flags->equals([true]),
            'contains' => $t->tags->contains(['a']), 'contains not' => $t->tags->contains(['q']), 'overlaps' => $t->tags->overlaps(['q', 'D"e']),
            'built' => Sql::array(1, 2, 3)->concat([4]),
        ]))[0] ?? [];

        self::assertSame([
            'second' => 'b c', 'count' => 4, 'max' => 5, 'trim' => ['a', 'b c'], 'concat' => ['a', 'b c', null, 'D"e', 'z'],
            'number' => '12345678901234567890123.45', 'cast' => ['true', 'false', null],
            // 'zz' is in none, but one element is NULL: it could be — NULL, as with IN
            'has' => true, 'has not' => null,
            // [true, false, NULL] = [true, false, NULL] depends on the NULLs: NULL; the second elements differ: FALSE
            'equal' => null, 'unequal' => false, 'shorter' => false,
            'contains' => true, 'contains not' => null, 'overlaps' => true,
            'built' => [1, 2, 3, 4],
        ], $row);
    }

    #[TestDox('Outside the array fails, as the standard says: a[0], a[5] of four, TRIM_ARRAY of more than there are')]
    public function testOutside(): void
    {
        $t = self::table();

        foreach (['index 0' => $t->tags->at(0), 'index 5' => $t->tags->at(5), 'trim 5' => $t->tags->trim(5)] as $case => $value) {
            try {
                $this->db()->fetchAll((new SelectQuery())->from($t)->where($t->id->equals(1))->select(['x' => $value]));
                self::fail('No error: ' . $case);
            } catch (QueryException $e) {
                self::assertStringContainsString('array element error', $e->getMessage(), $case);
            }
        }
    }

    #[TestDox('ARRAY_AGG in its order with NULLs among the elements, NULL over no rows; array() is empty instead')]
    public function testAggregate(): void
    {
        $g = new Table('a_groups', columns: [
            'id' => Column::integer()->primaryKey(), 'g' => Column::integer(), 'n' => Column::decimal(30, 2)->nullable(),
            's' => Column::text()->nullable(), 'b' => Column::boolean(),
        ]);
        $this->db()->execute(new DropTable([$g], ifExists: true));
        $this->db()->execute(new CreateTable($g));
        $this->db()->execute(new InsertQuery($g, new Values(
            ['id' => 1, 'g' => 1, 'n' => '12345678901234567890123.45', 's' => 'x"y', 'b' => true],
            ['id' => 2, 'g' => 1, 'n' => null, 's' => null, 'b' => false],
            ['id' => 3, 'g' => 2, 'n' => '7', 's' => 'z', 'b' => true],
        )));
        $q = (new SelectQuery())->from($g)->groupBy($g->g)->orderBy($g->g);
        $q = $q->select([
            'n' => $q->arrayAgg($g->n, [[$g->id, true]]), 's' => $q->arrayAgg($g->s, [$g->id]),
            'b' => $q->arrayAgg($g->b, [$g->id], filter: $g->id->greater(1)), 'ids' => $q->arrayAgg($g->id, [[$g->id, true]]),
        ]);

        self::assertSame([
            ['n' => [null, '12345678901234567890123.45'], 's' => ['x"y', null], 'b' => [false], 'ids' => [2, 1]],
            ['n' => ['7.00'], 's' => ['z'], 'b' => [true], 'ids' => [3]],
        ], $this->db()->fetchAll($q));

        $rows = $g->copy();
        $none = (new SelectQuery())->from($rows)->where($rows->id->greater(5))->select(['id' => $rows->id]);
        self::assertSame([['none' => []]], $this->db()->fetchAll((new SelectQuery())->select(['none' => $none->array()])));
        self::assertSame([['id' => 2, 'ids' => [2, 1]], ['id' => 3, 'ids' => [3]]], $this->db()->fetchAll(Sql::select("SELECT {$g}.id, x.array_agg(x.id ORDER BY x.id DESC) AS ids FROM {$g} CORRELATE {$g->copy()} x ON x.g = {$g}.g WHERE {$g}.id > 1 ORDER BY {$g}.id")));
        $all = (new SelectQuery())->from($g)->orderBy($g->id, desc: true)->select(['id' => $g->id]);
        self::assertSame([['ids' => [3, 2, 1]]], $this->db()->fetchAll((new SelectQuery())->select(['ids' => $all->array()])));
    }

    #[TestDox('The string syntax of the standard: ARRAY[…], a[i], CARDINALITY, TRIM_ARRAY, ||, = ANY, @>, &&, CAST(… AS T ARRAY), ARRAY_AGG; PostgreSQL\'s other spellings refused')]
    public function testStrings(): void
    {
        $t = self::table();
        $row = $this->db()->fetchAll(Sql::select("SELECT {$t}.tags[2] AS second, CARDINALITY({$t}.tags) AS elements, ARRAY_MAX_CARDINALITY({$t}.tags) AS most,
            TRIM_ARRAY({$t}.tags, 1) AS trimmed, {$t}.tags || ARRAY['z'] AS joined, 'a' = ANY ({$t}.tags) AS has, 'q' <> ALL ({$t}.tags) AS lacks,
            {$t}.tags @> ARRAY['a'] AS contains, {$t}.tags && ARRAY['q', 'b c'] AS overlaps, {$t}.nums = ARRAY[1, 2, NULL] AS equal,
            CAST({$t}.nums AS text ARRAY) AS texts FROM {$t} WHERE {$t}.id = 1"))[0] ?? [];

        self::assertSame([
            'second' => 'b c', 'elements' => 4, 'most' => 5, 'trimmed' => ['a', 'b c', null], 'joined' => ['a', 'b c', null, 'D"e', 'z'],
            'has' => true, 'lacks' => null, 'contains' => true, 'overlaps' => true, 'equal' => false,
            'texts' => ['1.00', '12345678901234567890123.45', null],
        ], $row);

        self::assertSame([['ids' => [2, 1]]], $this->db()->fetchAll(Sql::select("SELECT ARRAY_AGG({$t}.id ORDER BY {$t}.id DESC) AS ids FROM {$t}")));

        $refused = [
            'CARDINALITY(a)' => static fn () => Sql::select("SELECT array_length({$t}.tags, 1) FROM {$t}"),
            'a || ARRAY[x]' => static fn () => Sql::select("SELECT array_append({$t}.tags, 'x') FROM {$t}"),
        ];

        foreach ($refused as $hint => $parse) {
            try {
                $parse();
                self::fail('Accepted, instead of ' . $hint);
            } catch (\EugeneErg\Preparer\Syntax\SyntaxException $e) {
                self::assertStringContainsString($hint, $e->getMessage());
            }
        }
    }

    #[TestDox('Columns made by CREATE TABLE in the string syntax and read back from the schema keep their element type and their limit')]
    public function testSchema(): void
    {
        $this->db()->execute(Sql::statement('DROP TABLE IF EXISTS a_made'));
        $this->db()->execute(Sql::statement('CREATE TABLE a_made (id integer NOT NULL, tags varchar(20) ARRAY[5] NULL, nums numeric(30, 2) ARRAY NULL, small smallint ARRAY NOT NULL)'));
        $read = $this->db()->schema()->table('a_made');
        self::assertNotNull($read);
        $columns = $read->getColumns();

        self::assertSame(
            [[TypeKind::String, 20, 5], [TypeKind::Decimal, null, null], [TypeKind::Integer, null, null]],
            array_map(static fn (string $c): array => [$columns[$c]->type->element?->kind, $columns[$c]->type->element?->length, $columns[$c]->type->length], ['tags', 'nums', 'small']),
        );
        self::assertSame([2, 30, 2], [$columns['small']->type->element?->bytes, $columns['nums']->type->element?->precision, $columns['nums']->type->element?->scale]);

        try {
            Sql::statement('CREATE TABLE a_other (x integer[] NULL)');
            self::fail('integer[] accepted');
        } catch (\EugeneErg\Preparer\Syntax\SyntaxException $e) {
            self::assertStringContainsString('integer ARRAY', $e->getMessage());
        }
    }

    #[TestDox('UNNEST WITH ORDINALITY: a row for each element with its number; of two arrays the shorter runs on with NULL; a NULL or empty array gives none; LEFT JOIN keeps the row; in EXISTS too')]
    public function testUnnest(): void
    {
        $t = self::table();
        $tag = Unnest::of($t->tags);
        $q = (new SelectQuery())->from($t)->from($tag)->orderBy($t->id)->orderBy($tag->ordinality())
            ->select(['id' => $t->id, 'tag' => $tag->value(), 'n' => $tag->ordinality()]);

        self::assertSame([
            ['id' => 1, 'tag' => 'a', 'n' => 1], ['id' => 1, 'tag' => 'b c', 'n' => 2], ['id' => 1, 'tag' => null, 'n' => 3], ['id' => 1, 'tag' => 'D"e', 'n' => 4],
        ], $this->db()->fetchAll($q));

        $pair = Unnest::of($t->nums, $t->flags);
        $q = (new SelectQuery())->from($t)->from($pair)->orderBy($pair->ordinality())->select(['num' => $pair->value(), 'flag' => $pair->value(1)]);
        self::assertSame([
            ['num' => '1.00', 'flag' => true], ['num' => '12345678901234567890123.45', 'flag' => false], ['num' => null, 'flag' => null],
        ], $this->db()->fetchAll($q));

        self::assertSame([['id' => 1, 'x' => 'a'], ['id' => 2, 'x' => null]], $this->db()->fetchAll(Sql::select(
            "SELECT {$t}.id, u.x FROM {$t} LEFT JOIN UNNEST({$t}.tags) WITH ORDINALITY AS u(x, n) ON u.n = 1 ORDER BY {$t}.id",
        )));
        // MySQL 8.0 would answer this wrongly as a semijoin: kept a subquery there
        self::assertSame([['id' => 1]], $this->db()->fetchAll(Sql::select(
            "SELECT {$t}.id FROM {$t} WHERE EXISTS (FROM UNNEST({$t}.tags) AS u(x) WHERE u.x = 'b c')",
        )));
    }

    #[TestDox('SET a[i] = x as the standard says: inside — replaced; past the end — the array grows, NULLs between; a NULL array or an index below 1 fail')]
    public function testSetElement(): void
    {
        $t = self::table();
        $this->db()->execute((new UpdateQuery($t))->set(['tags' => $t->tags->with(1, 'A'), 'flags' => $t->flags->with(3, true)])->where($t->id->equals(1)));
        $this->db()->execute((new UpdateQuery($t))->set(['flags' => $t->flags->with(2, false)])->where($t->id->equals(2)));
        $this->db()->execute(Sql::statement("UPDATE {$t} SET tags[5] = 'z' WHERE {$t}.id = 1"));

        self::assertSame([
            ['tags' => ['A', 'b c', null, 'D"e', 'z'], 'flags' => [true, false, true]],
            ['tags' => [], 'flags' => [null, false]],
        ], $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->id)->select(['tags' => $t->tags, 'flags' => $t->flags])));

        foreach (['a NULL array' => [$t->nums->with(1, 1), 2], 'index 0' => [$t->nums->with(0, 1), 1]] as $case => [$value, $id]) {
            try {
                $this->db()->execute((new UpdateQuery($t))->set(['nums' => $value])->where($t->id->equals($id)));
                self::fail('No error: ' . $case);
            } catch (QueryException $e) {
                self::assertStringContainsString('null value in array target or array element error', $e->getMessage(), $case);
            }
        }
    }

    #[TestDox('< and > as rows compare: by the first elements that differ, NULL where a NULL decides, the shorter first; ORDER BY sorts so too, a NULL element greatest — the same in MySQL')]
    public function testOrder(): void
    {
        $cases = [[[1, 2], [1, 3]], [[1, 2], [1, 2, 0]], [[2], [1, 9]], [[1, null], [1, 2]], [[1, 2], [1, 2]], [[1], []], [[3, null], [2, 5]]];
        $select = [];

        foreach ($cases as $i => [$a, $b]) {
            $select["less $i"] = Sql::value($a)->less($b);
            $select["at most $i"] = Sql::value($a)->lessOrEquals($b);
        }

        $row = $this->db()->fetchAll((new SelectQuery())->select($select))[0] ?? [];
        self::assertSame([true, true, true, true, false, false, null, null, false, true, false, false, false, false], array_values($row));

        $s = new Table('a_sorted', columns: ['id' => Column::integer()->primaryKey(), 'a' => Column::array(Column::decimal(30, 2))->nullable(), 's' => Column::array(Column::text())]);
        $this->db()->execute(new DropTable([$s], ifExists: true));
        $this->db()->execute(new CreateTable($s));
        $this->db()->execute(new InsertQuery($s, new Values(
            ['id' => 1, 'a' => [1, null], 's' => ['b']], ['id' => 2, 'a' => [1, 2], 's' => ['a', 'z']], ['id' => 3, 'a' => [], 's' => []],
            ['id' => 4, 'a' => null, 's' => ['ab']], ['id' => 5, 'a' => ['-12345678901234567890.5'], 's' => ['a']], ['id' => 6, 'a' => ['-0.5'], 's' => ['a', null]],
        )));
        $ids = fn (SelectQuery $q): array => array_column($this->db()->fetchAll($q->select(["id" => $s->id])), 'id');

        self::assertSame([3, 5, 6, 2, 1, 4], $ids((new SelectQuery())->from($s)->orderBy($s->a)));
        self::assertSame([4, 1, 2, 6, 5, 3], $ids((new SelectQuery())->from($s)->orderBy($s->a, true)));
        self::assertSame([3, 5, 2, 6, 4, 1], $ids((new SelectQuery())->from($s)->orderBy($s->s)));

        try {
            Sql::value(['a'])->less(['b']);
            self::fail('Strings compared');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('collation', $e->getMessage());
        }
    }

    #[TestDox('An array of arrays compared and searched as the standard says: has / contains / overlaps by =, < by the first unequal inner arrays, ORDER BY, CAST of the leaves, ARRAY_AGG of decimals')]
    public function testNestedOrder(): void
    {
        $n = new Table('a_nested_order', columns: [
            'id' => Column::integer()->primaryKey(),
            'm' => Column::array(Column::array(Column::decimal(10, 2)))->nullable(),
            's' => Column::array(Column::array(Column::text()))->nullable(),
        ]);
        $this->db()->execute(new DropTable([$n], ifExists: true));
        $this->db()->execute(new CreateTable($n));
        $this->db()->execute(new InsertQuery($n, new Values(
            ['id' => 1, 'm' => [[1, 2], [3], [], null, [null]], 's' => [['b'], ['a', 'c']]],
            ['id' => 2, 'm' => [[1, 2], [4]], 's' => [['a']]],
            ['id' => 3, 'm' => [[1]], 's' => null],
            ['id' => 4, 'm' => [[1, 2]], 's' => [['a'], null]],
            ['id' => 5, 'm' => [[1, null]], 's' => []],
        )));
        // a table never analyzed is taken for ~1300 rows: PostgreSQL would compile these queries by JIT (docs/arrays.md)
        if ($this->pdo?->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $this->pdo->exec('ANALYZE a_nested_order');
        }

        self::assertSame([
            ['id' => 1, 'has' => true, 'empty' => true, 'none' => null, 'all' => true, 'some' => null, 'less' => true, 'more' => true, 'cast' => [[1, 2], [3], [], null, [null]]],
            ['id' => 2, 'has' => false, 'empty' => false, 'none' => false, 'all' => false, 'some' => true, 'less' => false, 'more' => true, 'cast' => [[1, 2], [4]]],
            ['id' => 3, 'has' => false, 'empty' => false, 'none' => false, 'all' => false, 'some' => false, 'less' => true, 'more' => false, 'cast' => [[1]]],
            ['id' => 4, 'has' => false, 'empty' => false, 'none' => false, 'all' => false, 'some' => false, 'less' => true, 'more' => true, 'cast' => [[1, 2]]],
            // [1, NULL] against [1, 2]: unknown, as the standard says
            ['id' => 5, 'has' => false, 'empty' => false, 'none' => false, 'all' => false, 'some' => false, 'less' => null, 'more' => null, 'cast' => [[1, null]]],
        ], $this->db()->fetchAll((new SelectQuery())->from($n)->orderBy($n->id)->select([
            'id' => $n->id, 'has' => $n->m->has([3]), 'empty' => $n->m->has([]), 'none' => $n->m->has([9]),
            'all' => $n->m->contains([[1, 2], [3]]), 'some' => $n->m->overlaps([[4], [7]]),
            'less' => $n->m->less([[1, 2], [4]]), 'more' => $n->m->greaterOrEquals([[1, 2]]),
            'cast' => $n->m->cast(ColumnType::array(ColumnType::integer())),
        ])));

        // the shorter first, a NULL after all — inner arrays as elements: [1] < [1, 2] < [1, NULL]
        self::assertSame([['id' => 3], ['id' => 4], ['id' => 1], ['id' => 2], ['id' => 5]], $this->db()->fetchAll((new SelectQuery())->from($n)->orderBy($n->m)->select(['id' => $n->id])));
        self::assertSame([['id' => 5], ['id' => 2], ['id' => 4], ['id' => 1], ['id' => 3]], $this->db()->fetchAll((new SelectQuery())->from($n)->orderBy($n->s)->orderBy($n->id)->select(['id' => $n->id])));

        $all = (new SelectQuery())->from($copy = $n->copy());
        self::assertSame([['all' => [[['1.00', '2.00'], ['4.00']], [['1.00']]]]], $this->db()->fetchAll(
            $all->where($copy->id->in(2, 3))->select(['all' => $all->arrayAgg($copy->m, [$copy->id])]),
        ));

        try {
            $n->m->cast(ColumnType::integer());
            self::fail('An array of arrays was cast to an array of values.');
        } catch (\InvalidArgumentException) {
        }
    }

    #[TestDox('An array of arrays, the standard\'s T ARRAY ARRAY: inner arrays of their own lengths, empty, NULL; at, count, trim, ||, SET a[i], = down to the leaves, UNNEST, ARRAY_AGG; jsonb in PostgreSQL; read back from the schema')]
    public function testDates(): void
    {
        $d = new Table('a_dates', columns: [
            'id' => Column::integer()->primaryKey(),
            'days' => Column::array(Column::date())->nullable(),
            'times' => Column::array(Column::dateTime(fraction: 3))->nullable(),
            'moments' => Column::array(Column::dateTime(timeZone: true))->nullable(),
            'ids' => Column::array(Column::uuid())->nullable(),
        ]);
        $this->db()->execute(new DropTable([$d], ifExists: true));
        $this->db()->execute(new CreateTable($d));
        $this->db()->execute(new InsertQuery($d, new Values(
            ['id' => 1, 'days' => [new DateTimeImmutable('2026-01-02'), null, new DateTimeImmutable('2025-12-31')],
                'times' => [new DateTimeImmutable('2026-01-02 03:04:05.678')], 'ids' => ['A0EEBC99-9C0B-4EF8-BB6D-6BB9BD380A11'],
                'moments' => [new DateTimeImmutable('2026-01-02 03:04:05.123456'), new DateTimeImmutable('2026-01-02 03:04:05')]],
            ['id' => 2, 'days' => null, 'times' => null, 'ids' => [], 'moments' => null],
        )));

        $show = static fn (mixed $v): mixed => is_array($v)
            ? array_map(static fn (mixed $e): mixed => $e instanceof DateTimeInterface ? $e->format('Y-m-d H:i:s.v') : $e, $v)
            : ($v instanceof DateTimeInterface ? $v->format('Y-m-d H:i:s.v') : $v);
        $rows = $this->db()->fetchAll((new SelectQuery())->from($d)->orderBy($d->id)->select([
            'days' => $d->days, 'times' => $d->times, 'ids' => $d->ids, 'first' => $d->days->at(1),
            'has' => $d->days->has(new DateTimeImmutable('2025-12-31')),
            'uuid' => $d->ids->has('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11'),
        ]));
        self::assertSame([
            ['days' => ['2026-01-02 00:00:00.000', null, '2025-12-31 00:00:00.000'], 'times' => ['2026-01-02 03:04:05.678'],
                'ids' => ['a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11'], 'first' => '2026-01-02 00:00:00.000', 'has' => true, 'uuid' => true],
            ['days' => null, 'times' => null, 'ids' => [], 'first' => null, 'has' => null, 'uuid' => false],
        ], array_map(static fn (array $r): array => array_map($show, $r), $rows));

        $rows = Unnest::of($d->days);
        self::assertSame(['2025-12-31 00:00:00.000', '2026-01-02 00:00:00.000'], array_map(
            static fn (array $r): mixed => $show($r['v']),
            $this->db()->fetchAll((new SelectQuery())->from($d)->from($rows)->where($rows->value()->isNull()->not())->orderBy($rows->value())->select(['v' => $rows->value()])),
        ));

        $all = (new SelectQuery())->from($copy = $d->copy());
        self::assertSame([['all' => [['2026-01-02 03:04:05.678'], null]]], array_map(
            static fn (array $r): array => ['all' => array_map($show, $r['all'])],
            $this->db()->fetchAll($all->select(['all' => $all->arrayAgg($copy->times, [$copy->id])])),
        ));

        $day = static fn (string $s): DateTimeImmutable => new DateTimeImmutable($s);
        $ops = (new SelectQuery())->from($d)->where($d->id->equals(1))->select([
            'less' => $d->days->less([$day('2026-01-02'), $day('2026-01-01')]), 'uuid' => $d->ids->less(['b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11']),
            'moment' => $d->moments->at(1), 'later' => $d->moments->greater([$day('2026-01-02 03:04:05')]), 'found' => $d->moments->has($day('2026-01-02 03:04:05')),
            'sorted' => $d->moments->cast(ColumnType::dateTime()), 'contains' => $d->days->contains([$day('2026-01-02')]),
            'overlaps' => $d->days->overlaps([$day('2020-01-01')]), 'with' => $d->days->with(2, $day('2030-01-01')),
            'concat' => $d->times->concat([$day('2027-01-01')]), 'built' => Sql::array($day('2026-05-06')),
        ]);
        self::assertSame([[
            // the NULL second day decides both: unknown
            'less' => null, 'uuid' => true,
            'moment' => '2026-01-02 03:04:05.123', 'later' => true, 'found' => true, 'sorted' => ['2026-01-02 03:04:05.123', '2026-01-02 03:04:05.000'],
            'contains' => true, 'overlaps' => null,
            'with' => ['2026-01-02 00:00:00.000', '2030-01-01 00:00:00.000', '2025-12-31 00:00:00.000'],
            'concat' => ['2026-01-02 03:04:05.678', '2027-01-01 00:00:00.000'], 'built' => ['2026-05-06 00:00:00.000'],
        ]], array_map(static fn (array $r): array => array_map($show, $r), $this->db()->fetchAll($ops)));

        // a moment comes back as the same moment, whatever zone it is shown in
        $back = $this->db()->fetchAll((new SelectQuery())->from($d)->where($d->id->equals(1))->select(['m' => $d->moments]))[0]['m'] ?? [];
        self::assertIsArray($back);
        self::assertSame(['2026-01-02 03:04:05.123456', '2026-01-02 03:04:05.000000'], array_map(
            static fn (mixed $e): string => $e instanceof DateTimeImmutable ? $e->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s.u') : 'not a date',
            $back,
        ));
        $moments = Unnest::of($d->moments);
        self::assertSame([['v' => '2026-01-02 03:04:05.000'], ['v' => '2026-01-02 03:04:05.123']], array_map(
            static fn (array $r): array => ['v' => $show($r['v'])],
            $this->db()->fetchAll((new SelectQuery())->from($d)->from($moments)->orderBy($moments->value())->select(['v' => $moments->value()])),
        ));
        $every = (new SelectQuery())->from($copy = $d->copy());
        self::assertSame([['all' => [['2026-01-02 03:04:05.123', '2026-01-02 03:04:05.000'], null]]], array_map(
            static fn (array $r): array => ['all' => array_map(static fn (mixed $a): mixed => is_array($a) ? array_map($show, $a) : $a, (array) $r['all'])],
            $this->db()->fetchAll($every->select(['all' => $every->arrayAgg($copy->moments, [$copy->id])])),
        ));
        self::assertSame([['id' => 1], ['id' => 2]], $this->db()->fetchAll((new SelectQuery())->from($d)->orderBy($d->moments)->select(['id' => $d->id])));

        // an array of uuids sorts by their text: the empty one first
        self::assertSame([['id' => 2], ['id' => 1]], $this->db()->fetchAll((new SelectQuery())->from($d)->orderBy($d->ids)->select(['id' => $d->id])));

        $read = $this->db()->schema()->table('a_dates')?->getColumns() ?? [];
        self::assertSame([TypeKind::Date, TypeKind::DateTime, TypeKind::Uuid, true], [
            $read['days']->type->element?->kind, $read['times']->type->element?->kind, $read['ids']->type->element?->kind, $read['moments']->type->element?->timeZone,
        ]);
    }

    /** A moment written in one zone is the same moment read in another, in arrays of arrays too. */
    public function testMomentsAcrossZones(): void
    {
        $m = new Table('a_moments', columns: [
            'id' => Column::integer()->primaryKey(),
            'm' => Column::array(Column::dateTime(timeZone: true))->nullable(),
            'n' => Column::array(Column::array(Column::dateTime(timeZone: true)))->nullable(),
        ]);
        $this->db()->execute(new DropTable([$m], ifExists: true));
        $this->db()->execute(new CreateTable($m));
        $zone = function (string $offset): void {
            $pdo = $this->pdo ?? throw new \LogicException('No connection.');
            // PostgreSQL reads '+03:00' as POSIX does, west of Greenwich: its zones by name
            $pdo->exec($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                ? "SET TIME ZONE '" . ($offset === '+03:00' ? 'Europe/Moscow' : 'UTC') . "'"
                : "SET time_zone = '$offset'");
        };
        $three = new DateTimeImmutable('2026-01-02 03:00:00+03:00'); // a moment: written with its offset, whatever the session's zone

        $zone('+03:00');
        $this->db()->execute(new InsertQuery($m, new Values(['id' => 1, 'm' => [$three], 'n' => [[$three], []]])));
        $zone('+00:00');
        $this->db()->execute(new InsertQuery($m, new Values(['id' => 2, 'm' => [new DateTimeImmutable('2026-01-02 00:00:00')], 'n' => [[new DateTimeImmutable('2026-01-02 00:00:00')], []]])));

        $row = $this->db()->fetchAll((new SelectQuery())->from($m)->where($m->id->equals(1))->select(['m' => $m->m, 'at' => $m->m->at(1)]))[0] ?? [];
        $utc = static fn (mixed $v): string => $v instanceof DateTimeImmutable ? $v->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : 'not a date';
        self::assertSame(['2026-01-02 00:00:00', '2026-01-02 00:00:00'], [$utc(is_array($row['m'] ?? null) ? $row['m'][0] : null), $utc($row['at'] ?? null)]);

        $other = $m->copy();
        self::assertSame([['m' => true, 'n' => true]], $this->db()->fetchAll((new SelectQuery())->from($m)->from($other)->where($m->id->equals(1))->where($other->id->equals(2))
            ->select(['m' => $m->m->equals($other->m), 'n' => $m->n->equals($other->n)])));
    }

    /** PostgreSQL's matrix (docs/arrays.md): an array of arrays as T[] of two dimensions keeps it. */
    public function testMatrix(): void
    {
        $m = new Table('a_matrix', columns: [
            'id' => Column::integer()->primaryKey(),
            'g' => Column::matrix(Column::integer(), rows: 3)->nullable(),
            'j' => Column::array(Column::array(Column::integer()))->nullable(),
        ]);
        $this->db()->execute(new DropTable([$m], ifExists: true));

        if ($this->pdo?->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            $this->expectException(\EugeneErg\Preparer\Exception\PlacementException::class);
            $this->db()->execute(new CreateTable($m));

            return;
        }

        $this->db()->execute(new CreateTable($m));
        $this->db()->execute(new InsertQuery($m, new Values(
            ['id' => 1, 'g' => [[1, 2], [3, null]], 'j' => [[5], [6, 7]]],
            ['id' => 2, 'g' => [], 'j' => null],
        )));
        // a matrix of a table not made by us, numbered from 0
        $this->db()->execute(Sql::statement("INSERT INTO a_matrix (id, g) VALUES (3, '[0:1][5:6]={{7,8},{9,10}}')"));

        self::assertSame([
            ['g' => [[1, 2], [3, null]]], ['g' => []], ['g' => [[7, 8], [9, 10]]],
        ], $this->db()->fetchAll((new SelectQuery())->from($m)->orderBy($m->id)->select(['g' => $m->g])));

        $row = $this->db()->fetchAll((new SelectQuery())->from($m)->where($m->id->equals(3))->select([
            'row' => $m->g->at(2), 'cell' => $m->g->at(2)->at(1), 'count' => $m->g->count(), 'width' => $m->g->at(1)->count(),
            'trim' => $m->g->trim(1), 'concat' => $m->g->concat([[11]]), 'with' => $m->g->with(1, [0]),
            'equal' => $m->g->equals([[7, 8], [9, 10]]), 'unequal' => $m->g->equals([[7, 8]]),
        ]))[0] ?? [];
        self::assertSame([
            'row' => [9, 10], 'cell' => 9, 'count' => 2, 'width' => 2, 'trim' => [[7, 8]],
            // what may break the rows' one length is the standard's array of arrays
            'concat' => [[7, 8], [9, 10], [11]], 'with' => [[0], [9, 10]],
            'equal' => true, 'unequal' => false,
        ], $row);

        // what is no matrix's own goes through the standard's array of arrays: has, <, ORDER BY, CAST
        self::assertSame([['has' => true, 'less' => true, 'cast' => [['7', '8'], ['9', '10']]]], $this->db()->fetchAll((new SelectQuery())->from($m)->where($m->id->equals(3))->select([
            'has' => $m->g->has([9, 10]), 'less' => $m->g->less([[7, 9]]), 'cast' => $m->g->cast(ColumnType::array(ColumnType::text())),
        ])));
        self::assertSame([['id' => 2], ['id' => 1], ['id' => 3]], $this->db()->fetchAll((new SelectQuery())->from($m)->orderBy($m->g)->select(['id' => $m->id])));

        $rows = Unnest::of($m->g);
        self::assertSame([['v' => [7, 8], 'n' => 1], ['v' => [9, 10], 'n' => 2]], $this->db()->fetchAll(
            (new SelectQuery())->from($m)->from($rows)->where($m->id->equals(3))->orderBy($rows->ordinality())->select(['v' => $rows->value(), 'n' => $rows->ordinality()]),
        ));

        // between a matrix and the standard's array of arrays: converted both ways, the matrix's rules checked
        $this->db()->execute((new \EugeneErg\Preparer\Query\UpdateQuery($m))->set(['j' => $m->g])->where($m->id->equals(3)));
        $this->db()->execute((new \EugeneErg\Preparer\Query\UpdateQuery($m))->set(['g' => $m->j->concat([[1, 2]])])->where($m->id->equals(3)));
        self::assertSame([['g' => [[7, 8], [9, 10], [1, 2]], 'j' => [[7, 8], [9, 10]]]], $this->db()->fetchAll((new SelectQuery())->from($m)->where($m->id->equals(3))->select(['g' => $m->g, 'j' => $m->j])));

        foreach ([[[1], [2, 3]], [[1], []]] as $bad) {
            try {
                $this->db()->execute((new \EugeneErg\Preparer\Query\UpdateQuery($m))->set(['g' => Sql::array(...array_map(static fn (array $r) => Sql::array(...$r), $bad))->concat([])])->where($m->id->equals(1)));
                self::fail('Not a matrix went in: ' . json_encode($bad));
            } catch (QueryException $e) {
                self::assertStringContainsString('not a matrix', $e->getMessage());
            }
        }

        try {
            $this->db()->execute(new InsertQuery($m, new Values(['id' => 4, 'g' => [[1], [2, 3]], 'j' => null])));
            self::fail('Rows of two lengths went in.');
        } catch (\InvalidArgumentException) {
        }

        // one dimension in a column declared a matrix (a table without our CHECK): no matrix
        $read = $this->db()->schema()->table('a_matrix')?->getColumns() ?? [];
        self::assertSame([true, 3, TypeKind::Integer], [$read['g']->type->matrix ?? null, $read['g']->type->length ?? null, $read['g']->type->element?->element?->kind]);
        $this->pdo->exec('ALTER TABLE a_matrix DROP CONSTRAINT a_matrix_g_type');
        $this->db()->execute(Sql::statement("INSERT INTO a_matrix (id, g) VALUES (5, '{1,2}')"));

        try {
            $this->db()->fetchAll((new SelectQuery())->from($m)->where($m->id->equals(5))->select(['c' => $m->g->count()]));
            self::fail('A one-dimensional array was counted as a matrix.');
        } catch (QueryException $e) {
            self::assertStringContainsString('not a matrix', $e->getMessage());
        }
    }

    #[TestDox('Arrays and JSON: toJson() writes the same JSON in both databases — dates as ISO strings, moments in UTC; asArray() reads a JSON array, each element checked to be of its kind')]
    public function testJson(): void
    {
        $t = new Table('a_json', columns: [
            'id' => Column::integer()->primaryKey(),
            'n' => Column::array(Column::decimal(10, 2))->nullable(),
            'd' => Column::array(Column::date())->nullable(),
            't' => Column::array(Column::dateTime())->nullable(),
            'm' => Column::array(Column::dateTime(timeZone: true))->nullable(),
            'u' => Column::array(Column::uuid())->nullable(),
            'b' => Column::array(Column::boolean())->nullable(),
            'g' => Column::array(Column::array(Column::integer()))->nullable(),
            'j' => Column::json()->nullable(),
        ]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'n' => [1.5, null], 'd' => [new DateTimeImmutable('2026-01-02')], 't' => [new DateTimeImmutable('2026-01-02 03:04:05.5')],
                'm' => [new DateTimeImmutable('2026-01-02 03:00:00')], 'u' => ['A0EEBC99-9C0B-4EF8-BB6D-6BB9BD380A11'], 'b' => [true, false, null],
                'g' => [[1], null, []], 'j' => Sql::json(['days' => ['2026-01-02', null], 'bad' => [1, 'x']])],
            ['id' => 2, 'n' => null, 'd' => null, 't' => null, 'm' => null, 'u' => null, 'b' => null, 'g' => null, 'j' => null],
        )));

        self::assertSame([
            ['n' => '[1.50, null]', 'd' => '["2026-01-02"]', 't' => '["2026-01-02T03:04:05.500000"]', 'm' => '["2026-01-02T03:00:00.000000+00:00"]',
                'u' => '["a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11"]', 'b' => '[true, false, null]', 'g' => '[[1], null, []]'],
            ['n' => null, 'd' => null, 't' => null, 'm' => null, 'u' => null, 'b' => null, 'g' => null],
        ], $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->id)->select([
            'n' => $t->n->toJson(), 'd' => $t->d->toJson(), 't' => $t->t->toJson(), 'm' => $t->m->toJson(),
            'u' => $t->u->toJson(), 'b' => $t->b->toJson(), 'g' => $t->g->toJson(),
        ])));

        // there and back: the same arrays
        self::assertSame([['n' => true, 'm' => true, 'g' => true]], $this->db()->fetchAll((new SelectQuery())->from($t)->where($t->id->equals(1))->select([
            'n' => $t->n->toJson()->asArray(ColumnType::decimal(10, 2))->equals([1.5, 7])->isNull(),
            'm' => $t->m->toJson()->asArray(ColumnType::dateTime(timeZone: true))->equals($t->m),
            'g' => $t->g->toJson()->asArray(ColumnType::array(ColumnType::integer()))->equals([[1], null, [2]])->not(),
        ])));

        $read = $this->db()->fetchAll((new SelectQuery())->from($t)->where($t->id->equals(1))->select([
            'days' => $t->j->get('days')->asArray(ColumnType::date())->count(), 'none' => $t->j->get('none')->asArray(ColumnType::integer()),
            'numbers' => Sql::json([1, 2.0, null])->asArray(ColumnType::integer()), 'decimals' => Sql::json([0.1, 2])->asArray(ColumnType::decimal(10, 2)),
            'uuids' => Sql::json(['A0EEBC99-9C0B-4EF8-BB6D-6BB9BD380A11'])->asArray(ColumnType::uuid()),
            'nested' => Sql::json([[1, 2], null, []])->asArray(ColumnType::array(ColumnType::integer())),
        ]))[0] ?? [];
        self::assertSame(['days' => 2, 'none' => null, 'numbers' => [1, 2, null], 'decimals' => ['0.10', '2.00'],
            'uuids' => ['a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11'], 'nested' => [[1, 2], null, []]], $read);

        // what is not of its kind fails, as ->number() of a string does; a time and a moment are not taken for each other
        foreach ([
            [$t->j->get('bad'), ColumnType::integer()], [Sql::json([1.5]), ColumnType::integer()], [Sql::json(['1']), ColumnType::integer()],
            [Sql::json([123456789]), ColumnType::decimal(5, 2)], [Sql::json(['02.01.2026']), ColumnType::date()], [Sql::json(['2026-02-30']), ColumnType::date()],
            [Sql::json(['2026-01-02T03:04:05+03:00']), ColumnType::dateTime()], [Sql::json(['2026-01-02T03:04:05']), ColumnType::dateTime(timeZone: true)],
            [Sql::json(['x']), ColumnType::uuid()], [Sql::json([1]), ColumnType::array(ColumnType::integer())], [Sql::json(['a' => 1]), ColumnType::integer()],
            [Sql::json(null), ColumnType::integer()],
        ] as $i => [$json, $type]) {
            try {
                $this->db()->fetchAll((new SelectQuery())->from($t)->where($t->id->equals(1))->select(['x' => $json->asArray($type)]));
                self::fail('Read as an array: case ' . $i);
            } catch (QueryException) {
            }
        }
    }

    #[TestDox('An array of times of day: kept as 03:04:05 in both databases, ordered, in JSON as such; out of a day or not a time — an error')]
    public function testTimesOfDay(): void
    {
        $t = new Table('a_times', columns: [
            'id' => Column::integer()->primaryKey(),
            'a' => Column::array(Column::time())->nullable(),
            'g' => Column::array(Column::array(Column::time()))->nullable(),
        ]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'a' => ['3:04:05', null, '23:59:59'], 'g' => [['10:00:00'], null]],
            ['id' => 2, 'a' => [], 'g' => null],
        )));

        self::assertSame([
            ['id' => 2, 'a' => [], 'g' => null, 'has' => false, 'less' => true, 'json' => '[]'],
            ['id' => 1, 'a' => ['03:04:05', null, '23:59:59'], 'g' => [['10:00:00'], null], 'has' => true, 'less' => true, 'json' => '["03:04:05", null, "23:59:59"]'],
        ], $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->a)->select([
            'id' => $t->id, 'a' => $t->a, 'g' => $t->g, 'has' => $t->a->has('03:04:05'), 'less' => $t->a->less(['04:00:00']), 'json' => $t->a->toJson(),
        ])));
        self::assertSame([['x' => ['01:02:03', null], 'y' => ['01:02:03.250000']]], $this->db()->fetchAll((new SelectQuery())->select([
            'x' => Sql::json(['01:02:03', null])->asArray(Column::time()), 'y' => Sql::json(['01:02:03.25'])->asArray(ColumnType::time(6)),
        ])));

        foreach (['25:00:00', 'junk'] as $bad) {
            try {
                $this->db()->execute(new InsertQuery($t, new Values(['id' => 3, 'a' => [$bad], 'g' => null])));
                self::fail('Not a time of day went in: ' . $bad);
            } catch (QueryException) {
            }
        }

        $read = $this->db()->schema()->table('a_times')?->getColumns() ?? [];
        self::assertSame([TypeKind::Time, TypeKind::Time], [$read['a']->type->element?->kind, $read['g']->type->element?->element?->kind]);
    }

    #[TestDox('An array of enums: PostgreSQL\'s own enum[] (its type <table>_<column>), JSON with the values in MySQL; sorted by the list, not as text; a value not in the list fails; the list changed, the values kept')]
    public function testEnums(): void
    {
        $t = new Table('a_enums', columns: ['id' => Column::integer()->primaryKey(), 'm' => Column::array(Column::enum(['sad', 'ok', 'happy']))->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new InsertQuery($t, new Values(['id' => 1, 'm' => ['happy', 'sad']], ['id' => 2, 'm' => ['ok']], ['id' => 3, 'm' => []], ['id' => 4, 'm' => ['sad', 'happy']])));

        self::assertSame([
            ['id' => 3, 'm' => [], 'sad' => false],
            ['id' => 4, 'm' => ['sad', 'happy'], 'sad' => true],
            ['id' => 2, 'm' => ['ok'], 'sad' => false],
            ['id' => 1, 'm' => ['happy', 'sad'], 'sad' => true],
        ], $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->m)->select(['id' => $t->id, 'm' => $t->m, 'sad' => $t->m->contains(['sad'])])));

        try {
            $this->db()->execute(new InsertQuery($t, new Values(['id' => 9, 'm' => ['angry']])));
            self::fail('A value not in the list went in.');
        } catch (QueryException) {
        }

        $read = $this->db()->schema()->table('a_enums')?->getColumns()['m']->type;
        self::assertSame([TypeKind::Array, TypeKind::Enum, ['sad', 'ok', 'happy']], [$read?->kind, $read?->element?->kind, $read?->element?->values]);

        $this->db()->execute(new \EugeneErg\Preparer\Ddl\AlterTable($t, ['m' => Column::array(Column::enum(['meh', 'sad', 'ok', 'happy']))->nullable()->change()]));
        $t = $this->db()->schema()->table('a_enums') ?? throw new \LogicException('No table.');
        self::assertSame([['meh', 'sad', 'ok', 'happy'], [['m' => ['happy', 'sad']], ['m' => ['ok']], ['m' => []], ['m' => ['sad', 'happy']]]], [
            $t->getColumns()['m']->type->element?->values, $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->id)->select(['m' => $t->m])),
        ]);
        $this->db()->execute(new DropTable([$t]));
    }

    #[TestDox('An array of intervals: months, durations, mixed ones — kept as their numbers, compared as docs/intervals.md says, in JSON as ISO 8601, "P1MT-24H" for parts of other signs')]
    public function testIntervals(): void
    {
        $t = new Table('a_intervals', columns: [
            'id' => Column::integer()->primaryKey(),
            'm' => Column::array(Column::months())->nullable(),
            'd' => Column::array(Column::duration())->nullable(),
            'x' => Column::array(Column::interval())->nullable(),
            'g' => Column::array(Column::array(Column::interval()))->nullable(),
        ]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $minus = static function (string $spec): DateInterval {
            $i = new DateInterval($spec);
            $i->invert = 1;

            return $i;
        };
        $monthLessDay = new DateInterval('P1M');
        $monthLessDay->d = -1;
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'm' => [new DateInterval('P1Y2M'), null, $minus('P1M')], 'd' => [new DateInterval('PT26H3M4S'), new DateInterval('PT0S')],
                'x' => [new DateInterval('P1M'), $monthLessDay, $minus('P1MT26H'), new DateInterval('PT1H')], 'g' => [[new DateInterval('P1M')], null]],
            ['id' => 2, 'm' => [], 'd' => null, 'x' => [new DateInterval('P1M'), new DateInterval('P30D')], 'g' => null],
        )));

        self::assertSame([
            ['m' => '["P1Y2M", null, "-P1M"]', 'd' => '["PT26H3M4S", "PT0S"]', 'x' => '["P1M", "P1MT-24H", "-P1MT26H", "PT1H"]', 'g' => '[["P1M"], null]'],
            ['m' => '[]', 'd' => null, 'x' => '["P1M", "PT720H"]', 'g' => null],
        ], $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->id)->select([
            'm' => $t->m->toJson(), 'd' => $t->d->toJson(), 'x' => $t->x->toJson(), 'g' => $t->g->toJson(),
        ])));

        // a month less a day against 29 days: 27 days after February 1, 30 after March 1 — unknown
        self::assertSame([
            ['has' => true, 'less' => null, 'shorter' => true, 'back' => true, 'month' => '+1 0'],
            ['has' => true, 'less' => false, 'shorter' => null, 'back' => true, 'month' => '+1 0'],
        ], array_map(static fn (array $r): array => [...$r, 'month' => $r['month'] instanceof DateInterval ? $r['month']->format('%R%m %d') : null], $this->db()->fetchAll(
            (new SelectQuery())->from($t)->orderBy($t->id)->select([
                'has' => $t->x->has(new DateInterval('P1M')), 'less' => $t->x->less([new DateInterval('P1M'), new DateInterval('P29D')]),
                'shorter' => $t->d->less([new DateInterval('PT27H')]), 'back' => $t->x->toJson()->asArray(ColumnType::interval())->equals($t->x),
                'month' => $t->x->at(1),
            ]),
        )));
        // ORDER BY as a column of them sorts: months first, then the time
        self::assertSame([['id' => 2], ['id' => 1]], $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->x)->select(['id' => $t->id])));

        $read = $this->db()->fetchAll((new SelectQuery())->select([
            'm' => Sql::json(['P1Y2M', '-P3M', null])->asArray(ColumnType::months())->toJson(),
            'd' => Sql::json(['PT26H3M4.5S', '-PT1S'])->asArray(ColumnType::duration())->toJson(),
            'x' => Sql::json(['P1MT-24H'])->asArray(ColumnType::interval())->toJson(),
        ]));
        self::assertSame([['m' => '["P1Y2M", "-P3M", null]', 'd' => '["PT26H3M4.5S", "-PT1S"]', 'x' => '["P1MT-24H"]']], $read);

        // what is not of its family, or no ISO 8601 of ours (P1D: a day of a calendar), fails
        foreach ([['PT1H', ColumnType::months()], ['P1D', ColumnType::duration()], ['P', ColumnType::interval()], [1, ColumnType::duration()]] as [$text, $type]) {
            try {
                $this->db()->fetchAll((new SelectQuery())->select(['x' => Sql::json([$text])->asArray($type)]));
                self::fail('Read as an interval: ' . json_encode($text));
            } catch (QueryException) {
            }
        }

        $columns = $this->db()->schema()->table('a_intervals')?->getColumns() ?? [];
        self::assertSame([TypeKind::Months, TypeKind::Duration, TypeKind::Interval, TypeKind::Interval], [
            $columns['m']->type->element?->kind, $columns['d']->type->element?->kind, $columns['x']->type->element?->kind, $columns['g']->type->element?->element?->kind,
        ]);
    }

    public function testNested(): void
    {
        $n = new Table('a_nested', columns: [
            'id' => Column::integer()->primaryKey(),
            'm' => Column::array(Column::array(Column::decimal(10, 2), max: 3))->nullable(),
            's' => Column::array(Column::array(Column::varchar(5)))->nullable(),
        ]);
        $this->db()->execute(new DropTable([$n], ifExists: true));
        $this->db()->execute(new CreateTable($n));
        $this->db()->execute(new InsertQuery($n, new Values(
            ['id' => 1, 'm' => [[1, 2], [3], [], null, [null]], 's' => [['a', 'b c'], ['D"e']]],
            ['id' => 2, 'm' => [], 's' => null],
        )));

        self::assertSame([
            ['m' => [['1.00', '2.00'], ['3.00'], [], null, [null]], 's' => [['a', 'b c'], ['D"e']]],
            ['m' => [], 's' => null],
        ], $this->db()->fetchAll((new SelectQuery())->from($n)->orderBy($n->id)->select(['m' => $n->m, 's' => $n->s])));

        $row = $this->db()->fetchAll((new SelectQuery())->from($n)->where($n->id->equals(1))->select([
            'second' => $n->m->at(2), 'cell' => $n->m->at(1)->at(2), 'none' => $n->m->at(4), 'count' => $n->m->count(), 'inner' => $n->m->at(1)->count(),
            'trim' => $n->m->trim(3), 'concat' => $n->m->concat([[9]]), 'equal' => $n->s->equals([['a', 'b c'], ['D"e']]),
            'unequal' => $n->s->equals([['a', 'x'], ['D"e']]), 'unknown' => $n->m->equals([[1, 2], [3], [], null, [null]]),
            'set' => $n->s->with(4, ['z']), 'built' => Sql::array(Sql::array(1, 2), Sql::array(3)),
        ]))[0] ?? [];

        self::assertSame([
            'second' => ['3.00'], 'cell' => '2.00', 'none' => null, 'count' => 5, 'inner' => 2,
            'trim' => [['1.00', '2.00'], ['3.00']], 'concat' => [['1.00', '2.00'], ['3.00'], [], null, [null], ['9.00']],
            // the NULL inner array and the NULL leaf decide: NULL, as the standard says
            'equal' => true, 'unequal' => false, 'unknown' => null,
            'set' => [['a', 'b c'], ['D"e'], null, ['z']], 'built' => [[1, 2], [3]],
        ], $row);

        $rows = Unnest::of($n->m);
        self::assertSame(
            [['v' => ['1.00', '2.00'], 'n' => 1], ['v' => ['3.00'], 'n' => 2], ['v' => [], 'n' => 3], ['v' => null, 'n' => 4], ['v' => [null], 'n' => 5]],
            $this->db()->fetchAll((new SelectQuery())->from($n)->from($rows)->where($n->id->equals(1))->orderBy($rows->ordinality())->select(['v' => $rows->value(), 'n' => $rows->ordinality()])),
        );

        $all = (new SelectQuery())->from($copy = $n->copy());
        self::assertSame([['all' => [[['a', 'b c'], ['D"e']], null]]], $this->db()->fetchAll($all->select(['all' => $all->arrayAgg($copy->s, [$copy->id])])));

        $read = $this->db()->schema()->table('a_nested')?->getColumns() ?? [];
        self::assertSame([TypeKind::Array, TypeKind::Array, TypeKind::Decimal, 3], [
            $read['m']->type->kind, $read['m']->type->element?->kind, $read['m']->type->element?->element?->kind, $read['m']->type->element?->length,
        ]);

        $this->db()->execute(Sql::statement('DROP TABLE IF EXISTS a_grid'));
        $this->db()->execute(Sql::statement('CREATE TABLE a_grid (id integer NOT NULL, g integer ARRAY[2] ARRAY NULL)'));
        $this->db()->execute(Sql::statement('INSERT INTO a_grid (id, g) VALUES (1, ARRAY[ARRAY[1, 2], ARRAY[3], NULL])'));
        $g = $this->db()->schema()->table('a_grid');
        self::assertNotNull($g);
        $this->db()->execute(Sql::statement("UPDATE {$g} SET g[4] = ARRAY[7] WHERE {$g}.id = 1"));
        self::assertSame([['g' => [[1, 2], [3], null, [7]], 'x' => 2, 'c' => 1]], $this->db()->fetchAll(Sql::select("SELECT {$g}.g, {$g}.g[1][2] AS x, CARDINALITY({$g}.g[2]) AS c FROM {$g}")));

        try {
            $this->db()->execute(Sql::statement('INSERT INTO a_grid (id, g) VALUES (2, ARRAY[ARRAY[1, 2, 3]])'));
            self::fail('An inner array longer than 2 went in.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
