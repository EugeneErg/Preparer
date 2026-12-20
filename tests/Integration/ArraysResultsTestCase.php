<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Database\QueryException;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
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

    #[TestDox('ARRAY_AGG in its order with NULLs among the elements, NULL over no rows; ARRAY(SELECT …) is empty instead')]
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
        self::assertSame([['ids' => [3, 2, 1]]], $this->db()->fetchAll(Sql::select("SELECT ARRAY(SELECT id FROM {$g} ORDER BY id DESC) AS ids")));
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
}
