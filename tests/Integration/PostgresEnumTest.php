<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Database\QueryException;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * PostgreSQL's own enum (docs/ddl.md, Т1): made, changed, renamed and dropped with its column; one already in
 * the database read and written; one the library made as text before still read. Skipped unless PREPARER_PG_DSN is set.
 */
final class PostgresEnumTest extends TestCase
{
    private ?PDO $pdo = null;

    private ?Connection $db = null;

    protected function setUp(): void
    {
        $dsn = getenv('PREPARER_PG_DSN');

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('PREPARER_PG_DSN is not set.');
        }

        $this->pdo = new PDO($dsn);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('DROP SCHEMA IF EXISTS preparer_enum CASCADE; CREATE SCHEMA preparer_enum; SET search_path TO preparer_enum, public');
        $this->db = new Connection($this->pdo);
    }

    private function db(): Connection
    {
        return $this->db ?? throw new \LogicException('No connection.');
    }

    /** @return list<string> */
    private function types(): array
    {
        $pdo = $this->pdo ?? throw new \LogicException('No connection.');

        $rows = $pdo->query("SELECT t.typname || ':' || string_agg(e.enumlabel, ',' ORDER BY e.enumsortorder) FROM pg_type t JOIN pg_enum e ON e.enumtypid = t.oid
            JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'preparer_enum' GROUP BY t.typname ORDER BY t.typname");

        /** @var list<string> */
        return $rows === false ? [] : $rows->fetchAll(PDO::FETCH_COLUMN);
    }

    #[TestDox('An enum column is a type of its own, <table>_<column>: made with the table, its values changed (a value in use cannot go), renamed with the table and the column, dropped with them')]
    public function testLifecycle(): void
    {
        $t = new Table('e_rows', columns: ['id' => Column::integer()->primaryKey(), 'level' => Column::enum(['low', 'high'])]);
        $this->db()->execute(new CreateTable($t));
        self::assertSame(['e_rows_level:low,high'], $this->types());

        $this->db()->execute(new InsertQuery($t, new Values(['id' => 1, 'level' => 'high'], ['id' => 2, 'level' => 'low'])));
        // a value between the others, as its place in the list
        $this->db()->execute((new AlterTable($t))->alterColumn('level', Column::enum(['low', 'mid', 'high'])));
        self::assertSame(['e_rows_level:low,mid,high'], $this->types());

        $t = $this->db()->schema()->table('e_rows') ?? throw new \LogicException('No table.');
        $this->db()->execute(new InsertQuery($t, new Values(['id' => 3, 'level' => 'mid'])));
        self::assertSame([['id' => 2], ['id' => 3], ['id' => 1]], $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->level)->select(['id' => $t->id])));
        // a value not in the list is not equal, as in MySQL — not an error
        self::assertSame([], $this->db()->fetchAll((new SelectQuery())->from($t)->where($t->level->equals('none'))->select(['id' => $t->id])));

        try {
            $this->db()->execute((new AlterTable($t))->alterColumn('level', Column::enum(['low', 'high'])));
            self::fail('A value in use went.');
        } catch (QueryException $e) {
            self::assertStringContainsString('invalid input value for enum', $e->getMessage());
        }

        self::assertSame(['e_rows_level:low,mid,high'], $this->types());

        $this->db()->execute((new AlterTable($t))->renameColumn('level', 'grade'));
        self::assertSame(['e_rows_grade:low,mid,high'], $this->types());
        $t = $this->db()->schema()->table('e_rows') ?? throw new \LogicException('No table.');
        $this->db()->execute(new RenameTable($t, 'e_items'));
        self::assertSame(['e_items_grade:low,mid,high'], $this->types());

        $t = $this->db()->schema()->table('e_items') ?? throw new \LogicException('No table.');
        self::assertSame([TypeKind::Enum, ['low', 'mid', 'high']], [$t->getColumns()['grade']->type->kind, $t->getColumns()['grade']->type->values]);
        $this->db()->execute(new DropTable([$t]));
        self::assertSame([], $this->types());
    }

    #[TestDox('An enum already in the database is read with its values and written to, compared as text')]
    public function testExisting(): void
    {
        $pdo = $this->pdo ?? throw new \LogicException('No connection.');
        $pdo->exec("CREATE TYPE mood AS ENUM ('sad', 'ok', 'happy'); CREATE TABLE e_old (id integer, m mood, ms mood[])");
        $t = $this->db()->schema()->table('e_old') ?? throw new \LogicException('No table.');

        self::assertSame([TypeKind::Enum, ['sad', 'ok', 'happy'], 'mood'], [$t->getColumns()['m']->type->kind, $t->getColumns()['m']->type->values, $t->getColumns()['m']->type->raw]);
        // an array of it: an array of the enum, not a set (a set's enum is marked)
        self::assertSame([TypeKind::Array, TypeKind::Enum, 'mood'], [$t->getColumns()['ms']->type->kind, $t->getColumns()['ms']->type->element?->kind, $t->getColumns()['ms']->type->element?->raw]);

        $this->db()->execute(new InsertQuery($t, new Values(['id' => 1, 'm' => 'happy', 'ms' => ['happy', 'sad', 'happy']], ['id' => 2, 'm' => 'sad', 'ms' => ['ok']])));
        $ms = new \EugeneErg\Preparer\Type\ArrayType($t->ms->expression);
        self::assertSame([['id' => 2, 'other' => false, 'ms' => ['ok'], 'sad' => false], ['id' => 1, 'other' => false, 'ms' => ['happy', 'sad', 'happy'], 'sad' => true]],
            $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->m)->select([
                'id' => $t->id, 'other' => $t->m->equals('angry'), 'ms' => $t->ms, 'sad' => $ms->contains(['sad']),
            ])));
    }
}
