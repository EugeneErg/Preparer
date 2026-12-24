<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Bytes come back as they were given, whatever is in them, and are compared as bytes (docs/bytes.md). */
abstract class BytesResultsTestCase extends TestCase
{
    /** A NUL, no letter of UTF-8, what PostgreSQL would read as one byte 'A', quotes. */
    private const VALUES = [1 => "a\0b\xff", 2 => '\x41', 3 => "'\\'", 4 => ''];

    private ?Connection $db = null;

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->db = new Connection(new PDO($dsn));
        $this->db->execute(new DropTable([self::files()], ifExists: true));
        $this->db->execute(new CreateTable(self::files()));

        foreach (self::VALUES as $id => $bytes) {
            $this->db->execute((new InsertQuery(self::files()))->set(['id' => $id, 'b' => $bytes]));
        }
    }

    protected function tearDown(): void
    {
        $this->db?->execute(new DropTable([self::files()], ifExists: true));
    }

    #[TestDox('Every byte of the 256 is kept: given in the query, given later, said to be bytes where the table is not described')]
    public function testKept(): void
    {
        $files = self::files();
        $all = implode('', array_map('chr', range(0, 255)));
        $this->db()->execute(Sql::insert("INSERT INTO {$files} (id, b) VALUES (10, :b), (11, X'00Ff')", ['b' => $all]));
        $this->db()->execute(Sql::insert("INSERT INTO {$files} (id, b) VALUES (:id, :b)"), ['id' => 12, 'b' => $all]);
        $this->db()->execute((new InsertQuery(new Table('bytes_files')))->set(['id' => 13, 'b' => Sql::bytes($all)]));
        $this->db()->execute((new InsertQuery(new Table('bytes_files')))->set(['id' => 14, 'b' => Column::binary()->value($all)]));
        $this->db()->execute(Sql::insert("INSERT INTO bytes_files (id, b) VALUES (15, X'00ff')"));

        self::assertSame(
            self::VALUES + [10 => $all, 11 => "\0\xff", 12 => $all, 13 => $all, 14 => $all, 15 => "\0\xff"],
            array_column($this->db()->fetchAll(Sql::select("SELECT id, b FROM {$files} ORDER BY id")), 'b', 'id'),
        );
        self::assertSame($all, $this->db()->fetchValue(Sql::select('SELECT b FROM bytes_files WHERE id = 10')), 'the table is not described');
    }

    #[TestDox('A string next to bytes is bytes: in comparisons, lists, rows, COALESCE, CASE, ||, a table of values, a subquery')]
    public function testMet(): void
    {
        foreach ([
            'b = :x' => [1], 'b = :y' => [2], 'b IN (:x, :y)' => [1, 2], 'b BETWEEN :x AND :x' => [1], 'b IS NOT DISTINCT FROM :y' => [2],
            '(id, b) = (2, :y)' => [2], '(id, b) IN ((1, :x), (2, :x))' => [1], "b = X'6100' || :rest" => [1], 'COALESCE(NULLIF(b, :x), :y) = :y' => [1, 2],
            'b = CASE WHEN id = 1 THEN :x ELSE :y END' => [1, 2], "b = X'5c783431'" => [2], "b = X''" => [4],
        ] as $where => $ids) {
            $given = array_filter(['x' => self::VALUES[1], 'y' => self::VALUES[2], 'rest' => "b\xff"], static fn (string $name): bool => str_contains($where, ':' . $name), ARRAY_FILTER_USE_KEY);
            $q = Sql::select('SELECT id FROM ' . self::files() . " WHERE $where ORDER BY id", $given); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
            self::assertSame($ids, array_column($this->db()->fetchAll($q), 'id'), $where);
        }

        $files = self::files();
        self::assertSame([['v' => 2, 'id' => 1]], $this->db()->fetchAll(Sql::select(
            "SELECT v.id AS v, f.id FROM (VALUES (1, X'00'), (2, :x)) AS v (id, b) JOIN {$files} f ON f.b = v.b",
            ['x' => self::VALUES[1]],
        )));
        self::assertSame([['id' => 2]], $this->db()->fetchAll(Sql::select("SELECT q.id FROM (FROM {$files} o) q WHERE q.b = :y", ['y' => self::VALUES[2]])));
    }

    #[TestDox('Changed: UPDATE and ON CONFLICT write bytes; a default of bytes is written and read back')]
    public function testChanged(): void
    {
        $files = self::files();
        $this->db()->execute(Sql::statement("UPDATE {$files} SET b = COALESCE(:none, b), mark = CASE WHEN id = 1 THEN :a ELSE :b END WHERE id < 3", ['none' => null, 'a' => "\0", 'b' => '\\\\']));
        $this->db()->execute(Sql::statement("INSERT INTO {$files} (id, b) VALUES (3, :b) ON CONFLICT (id) DO UPDATE SET b = excluded.b || :c", ['b' => "\xff", 'c' => "\0"]));

        self::assertSame([
            ['id' => 1, 'b' => self::VALUES[1], 'mark' => "\0"], ['id' => 2, 'b' => self::VALUES[2], 'mark' => '\\\\'], ['id' => 3, 'b' => "\xff\0", 'mark' => "\0'\xff\\"],
        ], $this->db()->fetchAll(Sql::select("SELECT id, b, mark FROM {$files} WHERE id < 4 ORDER BY id")));

        $default = $this->db()->schema()->table('bytes_files')?->getColumns()['mark']->default;
        self::assertInstanceOf(Literal::class, $default);
        self::assertSame("\0'\xff\\", $default->value);
    }

    #[TestDox('Printed, any bytes are a text to be read; a secret of them is ***; inside JSON they are refused')]
    public function testPrinted(): void
    {
        $files = self::files();
        self::assertStringContainsString('610062ff', $this->db()->compile(Sql::select("SELECT id FROM {$files} WHERE b = :x", ['x' => self::VALUES[1]]))->printable());
        self::assertStringContainsString("X'6100'", $this->db()->compile(Sql::select('SELECT id FROM bytes_files WHERE b = :x', ['x' => "a\0"]))->printable(), 'not known to be bytes');

        $secret = new SelectQuery(['id' => $files->id], (new Rows())->from($files)->where($files->b->equals(Sql::secret(self::VALUES[1]))));
        self::assertStringContainsString("'***'", $this->db()->compile($secret)->printable());
        self::assertSame(1, $this->db()->fetchValue($secret));

        $this->expectException(PlacementException::class);
        $this->db()->compile(Sql::select("SELECT JSON_OBJECT('b' VALUE b) AS j FROM {$files}"));
    }

    private function db(): Connection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }

    /**
     * @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, b: Column<\EugeneErg\Preparer\Type\StringType>, mark: Column<\EugeneErg\Preparer\Type\StringType>}>
     */
    private static function files(): Table
    {
        static $table = null;

        return $table ??= new Table('bytes_files', columns: [
            'id' => Column::integer()->primaryKey(),
            'b' => Column::binary(),
            'mark' => Column::bytes(4)->default("\0'\xff\\"),
        ]);
    }
}
