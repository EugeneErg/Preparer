<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Query\SelectQuery;
use Tests\Connection;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Sets (docs/set.md): MySQL's SET, an array of PostgreSQL's own enum — the same answers.
 */
abstract class SetResultsTestCase extends TestCase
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
    }

    private function db(): Connection
    {
        return $this->db ?? throw new \LogicException('No connection.');
    }

    #[TestDox('A set: written as text in any order or as a list, read back in its list\'s order; has, hasAll, with, without, count, = of any order, sorted by its bits as MySQL sorts it; its list changed with the values kept')]
    public function testSets(): void
    {
        $t = new Table('s_rows', columns: ['id' => Column::integer()->primaryKey(), 'tags' => Column::set(['a', 'b', 'c'])->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new InsertQuery($t, new Values(['id' => 1, 'tags' => 'c,a'], ['id' => 2, 'tags' => ['b']], ['id' => 3, 'tags' => ''], ['id' => 4, 'tags' => null])));

        self::assertSame([
            ['tags' => ['a', 'c'], 'a' => true, 'b or c' => true, 'a and c' => true, 'with b' => ['a', 'b', 'c'], 'without a' => ['c'], 'count' => 2, 'c,a' => true, 'empty' => false],
            ['tags' => ['b'], 'a' => false, 'b or c' => true, 'a and c' => false, 'with b' => ['b'], 'without a' => ['b'], 'count' => 1, 'c,a' => false, 'empty' => false],
            ['tags' => [], 'a' => false, 'b or c' => false, 'a and c' => false, 'with b' => ['b'], 'without a' => [], 'count' => 0, 'c,a' => false, 'empty' => true],
            ['tags' => null, 'a' => null, 'b or c' => null, 'a and c' => null, 'with b' => null, 'without a' => null, 'count' => null, 'c,a' => null, 'empty' => null],
        ], $this->db()->fetchAll(new SelectQuery([
            'tags' => $t->tags, 'a' => $t->tags->has('a'), 'b or c' => $t->tags->has(['b', 'c']), 'a and c' => $t->tags->hasAll(['a', 'c']),
            'with b' => $t->tags->with('b'), 'without a' => $t->tags->without(['a']), 'count' => $t->tags->count(), 'c,a' => $t->tags->equals('c,a'), 'empty' => $t->tags->isEmpty(),
        ], (new Rows())->from($t)->orderBy($t->id))));

        // by the bits: '' 0, 'b' 2, 'a,c' 5 — NULL last
        self::assertSame([['id' => 3], ['id' => 2], ['id' => 1], ['id' => 4]], $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->orderBy($t->tags))));

        $this->db()->execute((new UpdateQuery($t))->set(['tags' => $t->tags->with('b')])->where($t->id->equals(1)));
        self::assertSame([['tags' => ['a', 'b', 'c']]], $this->db()->fetchAll(new SelectQuery(['tags' => $t->tags], (new Rows())->from($t)->where($t->id->equals(1)))));

        $read = $this->db()->schema()->table('s_rows')?->getColumns()['tags']->type;
        self::assertSame([TypeKind::Set, ['a', 'b', 'c']], [$read?->kind, $read?->values]);

        // a value before the others: the values kept by their names
        $this->db()->execute(new AlterTable($t, ['tags' => Column::set(['x', 'a', 'b', 'c'])->nullable()->change()]));
        $t = $this->db()->schema()->table('s_rows') ?? throw new \LogicException('No table.');
        self::assertSame([['x', 'a', 'b', 'c'], [['tags' => ['a', 'b', 'c']], ['tags' => ['b']], ['tags' => []], ['tags' => null]]], [
            $t->getColumns()['tags']->type->values, $this->db()->fetchAll(new SelectQuery(['tags' => $t->tags], (new Rows())->from($t)->orderBy($t->id))),
        ]);
        $this->db()->execute(new DropTable([$t]));
    }

    #[TestDox('The 64th value: its bit is the sign of PostgreSQL\'s bigint; it reads back and sorts last, as MySQL\'s unsigned number')]
    public function testSixtyFour(): void
    {
        $values = array_map(static fn (int $i): string => "v$i", range(0, 63));
        $t = new Table('s_wide', columns: ['id' => Column::integer()->primaryKey(), 'tags' => Column::set($values)]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new InsertQuery($t, new Values(['id' => 1, 'tags' => ['v63']], ['id' => 2, 'tags' => ['v0', 'v62']])));

        self::assertSame([['id' => 2, 'tags' => ['v0', 'v62'], 'n' => 2], ['id' => 1, 'tags' => ['v63'], 'n' => 1]],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id, 'tags' => $t->tags, 'n' => $t->tags->count()], (new Rows())->from($t)->orderBy($t->tags))));
        $this->db()->execute(new DropTable([$t]));
    }

    #[TestDox('SET(…) in CREATE TABLE')]
    public function testStringSyntax(): void
    {
        $this->db()->execute(Sql::statement('DROP TABLE IF EXISTS s_text'));
        $this->db()->execute(Sql::statement("CREATE TABLE s_text (id integer NOT NULL, tags SET('red', 'green') NULL)"));
        $type = $this->db()->schema()->table('s_text')?->getColumns()['tags']->type;
        self::assertSame([TypeKind::Set, ['red', 'green']], [$type?->kind, $type?->values]);
        $this->db()->execute(Sql::statement('DROP TABLE s_text'));
    }
}
