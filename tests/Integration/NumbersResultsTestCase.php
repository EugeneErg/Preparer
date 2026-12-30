<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Functions of numbers MySQL has not or has otherwise, the same in both databases (docs/functions.md). */
abstract class NumbersResultsTestCase extends TestCase
{
    private ?Connection $db = null;

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->db = new Connection(new PDO($dsn));
        $t = self::table();
        $this->db->execute(new DropTable([$t], ifExists: true));
        $this->db->execute(new CreateTable($t));
        $this->db->execute((new Rows())->insert($t, ['id' => 1, 'a' => 12, 'b' => 18, 'x' => '45.50', 'd' => 0.3, 's' => 'Жук']));
    }

    protected function tearDown(): void
    {
        $this->db?->execute(new DropTable([self::table()], ifExists: true));
    }

    #[DataProvider('values')]
    #[TestDox('$value')]
    public function testValue(string $value, int|float|string|null $expected): void
    {
        $t = self::table();
        $found = $this->db()->fetchValue(Sql::select("SELECT $value AS v FROM {$t} t")); // @phpstan-ignore preparer.rawInterpolation (the test passes strings through)
        is_float($expected) ? self::assertEqualsWithDelta($expected, $found, 1e-15) : self::assertEquals($expected, $found);
        self::assertSame($expected === null, $found === null);
    }

    /** @return iterable<array{string, int|float|string|null}> */
    public static function values(): iterable
    {
        yield ['PI()', M_PI];
        // constants alone in CASE and COALESCE are of their own type, not texts
        yield ['SUM(CASE WHEN t.a = 12 THEN 1 ELSE 0 END)', 1];
        yield ['CASE WHEN t.a = 12 THEN 1 ELSE 0 END + 1', 2];
        yield ['CASE WHEN CASE WHEN t.a = 12 THEN 10 ELSE 9 END > CASE WHEN t.a = 12 THEN 9 ELSE 0 END THEN 1 ELSE 0 END', 1];
        yield ['ABS(COALESCE(NULL, 0 - 3))', 3];
        yield ['AVG(COALESCE(NULL, 3000000000))', 3000000000];
        yield ['LEFT(t.s, CASE WHEN t.a = 12 THEN 2 ELSE 1 END)', 'Жу'];
        yield ['CASE WHEN CASE WHEN t.a = 12 THEN TRUE ELSE FALSE END THEN 5 END', 5];
        yield ['GCD(t.a, t.b)', 6];
        yield ['GCD(0 - t.a, 18)', 6];
        yield ['GCD(0, 5)', 5];
        yield ['GCD(0, 0)', 0];
        yield ['GCD(t.a, t.none)', null];
        yield ['LCM(4, 6)', 12];
        yield ['LCM(0 - t.a, t.b)', 36];
        yield ['LCM(t.a, 0)', 0];
        yield ['LCM(t.none, 0)', null];
        yield ['FACTORIAL(0)', 1];
        yield ['FACTORIAL(t.a - 7)', 120];
        yield ['FACTORIAL(50)', '30414093201713378043612608166064768844377641568960512000000000000'];
        yield ['FACTORIAL(t.none)', null];
        yield ['WIDTH_BUCKET(t.x, 0, 100, 5)', 3];
        yield ['WIDTH_BUCKET(t.x, 100, 0, 5)', 3];
        yield ['WIDTH_BUCKET(100, 0, 100, 5)', 6];
        yield ['WIDTH_BUCKET(0 - t.x, 0, 100, 5)', 0];
        yield ['WIDTH_BUCKET(0, 0, 100, 5)', 1];
        yield ['WIDTH_BUCKET(0.99999, 0, 3, 3)', 1];
        yield ['WIDTH_BUCKET(t.d, 0, 0.9, 3)', 2];
        yield ['WIDTH_BUCKET(t.x, 0, 100, t.none)', null];
        yield ['BIT_COUNT(22)', 3];
        yield ['BIT_COUNT(0 - 1)', 64];
        yield ['TO_HEX(255)', 'ff'];
        yield ['TO_HEX(0 - t.a)', 'fffffffffffffff4'];
        yield ['ASCII(t.s)', 1046];
        yield ["ASCII('😀')", 128512];
        yield ["ASCII('')", 0];
        yield ["ASCII('abc')", 97];
        yield ['CHR(1046)', 'Ж'];
        yield ['CHR(ASCII(t.s) + 1)', 'З'];
        yield ['CHR(128512)', '😀'];
        yield ['CHR(t.none)', null];
    }

    #[TestDox('By objects, in a condition and in a change too')]
    public function testObjects(): void
    {
        $t = self::table();
        $rows = (new Rows())->from($t)->where($t->a->gcd($t->b)->equals(6));
        self::assertEquals(
            ['gcd' => 6, 'lcm' => 60, 'fact' => 24, 'bucket' => 3, 'bits' => 2, 'hex' => 'c', 'code' => 1046, 'char' => 'Z', 'pi' => 3],
            $this->db()->fetchOne($rows->select([
                'gcd' => $t->b->gcd($t->a), 'lcm' => $t->a->lcm(10), 'fact' => $t->a->minus(8)->factorial(), 'bucket' => $t->x->widthBucket(0, '100', 5),
                'bits' => $t->a->bitCount(), 'hex' => $t->a->toHex(), 'code' => $t->s->ascii(), 'char' => Sql::chr(90), 'pi' => Sql::pi()->truncate(),
            ])),
        );
        self::assertSame(1, $this->db()->execute($rows->update($t, ['a' => $t->a->lcm($t->b), 'b' => $t->a->gcd(8)->factorial()->toInteger()])));
        self::assertEquals(['a' => 36, 'b' => 24], $this->db()->fetchOne((new Rows())->from($t)->select(['a' => $t->a, 'b' => $t->b])));
    }

    #[DataProvider('wrong')]
    #[TestDox('The database fails: $value')]
    public function testWrong(string $value): void
    {
        $t = self::table();
        $query = Sql::select("SELECT $value AS v FROM {$t} t"); // @phpstan-ignore preparer.rawInterpolation (the test passes strings through)
        $this->expectException(QueryException::class);
        $this->db()->fetchValue($query);
    }

    /** @return iterable<array{string}> */
    public static function wrong(): iterable
    {
        yield ['FACTORIAL(0 - t.a)'];
        yield ['WIDTH_BUCKET(t.x, 5, 5, 3)'];
        yield ['WIDTH_BUCKET(t.x, 0, 5, t.a - 12)'];
        yield ['CHR(t.a - 12)'];
        yield ['CHR(t.a + 55300)'];
        yield ['LCM(900000000000000001, t.a)'];
    }

    #[DataProvider('refused')]
    #[TestDox('Refused when it is read: $value')]
    public function testRefused(string $value, string $message): void
    {
        $t = self::table();
        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage($message);
        Sql::select("SELECT $value AS v FROM {$t} t"); // @phpstan-ignore preparer.rawInterpolation (the test passes strings through)
    }

    /** @return iterable<array{string, string}> */
    public static function refused(): iterable
    {
        yield ['GCD(t.x, 2)', 'whole numbers'];
        yield ['TO_HEX(1.5)', 'whole numbers'];
        yield ['GCD(t.s, 2)', 'takes numbers'];
        yield ['WIDTH_BUCKET(t.x, 0, 5, 0)', 'at least one part'];
        yield ['CHR(0)', 'No character has the code 0'];
        yield ['ORD(t.s)', 'Write ASCII(x)'];
    }

    private function db(): Connection
    {
        return $this->db ?? self::fail('No database.');
    }

    /**
     * @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, a: Column<\EugeneErg\Preparer\Type\NumericType>, b: Column<\EugeneErg\Preparer\Type\NumericType>,
     *     x: Column<\EugeneErg\Preparer\Type\NumericType>, d: Column<\EugeneErg\Preparer\Type\NumericType>, none: Column<\EugeneErg\Preparer\Type\NumericType>, s: Column<\EugeneErg\Preparer\Type\StringType>}>
     */
    private static function table(): Table
    {
        static $table = null;

        return $table ??= new Table('numbers_rows', columns: [
            'id' => Column::integer()->primaryKey(),
            'a' => Column::bigInt(),
            'b' => Column::integer(),
            'x' => Column::decimal(10, 2),
            'd' => Column::double(),
            'none' => Column::integer()->nullable(),
            's' => Column::text(),
        ]);
    }
}
