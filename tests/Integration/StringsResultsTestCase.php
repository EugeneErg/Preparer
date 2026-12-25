<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Enum\Encoding;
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

/** Functions of strings give the answers of PostgreSQL in both databases (docs/functions.md). */
abstract class StringsResultsTestCase extends TestCase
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
        $this->db->execute((new Rows())->insert($t, ['id' => 1, 's' => 'ann@mail.com', 'n' => 2, 'body' => "\0A\xff"]));
    }

    protected function tearDown(): void
    {
        $this->db?->execute(new DropTable([self::table()], ifExists: true));
    }

    #[DataProvider('values')]
    #[TestDox('$value')]
    public function testValue(string $value, mixed $expected): void
    {
        $t = self::table();
        self::assertSame($expected, $this->db()->fetchValue(Sql::select("SELECT $value AS v FROM {$t} t"))); // @phpstan-ignore preparer.rawInterpolation (the test passes strings through)
    }

    /** @return iterable<array{string, mixed}> */
    public static function values(): iterable
    {
        $of = static fn (string $value, mixed $expected): array => [$value, $expected];

        yield $of("REPEAT('ab', t.n)", 'abab');
        yield $of("REPEAT(t.s, -1)", '');
        yield $of("SPLIT_PART(t.s, '@', 2)", 'mail.com');
        yield $of("SPLIT_PART(t.s, '@', 3)", '');
        yield $of("SPLIT_PART(t.s, '@', -1)", 'mail.com');
        yield $of("SPLIT_PART(t.s, '@', -3)", '');
        yield $of("SPLIT_PART(t.s, 'zz', t.n - 1)", 'ann@mail.com');
        yield $of("SPLIT_PART('aaa', 'aa', t.n)", 'a');
        yield $of("SPLIT_PART('aaa', 'aa', 0 - t.n)", '');
        yield $of("SPLIT_PART(t.s, '', 1)", 'ann@mail.com');
        yield $of("SPLIT_PART(t.s, '', 2)", '');
        yield $of("SPLIT_PART(t.none, '@', 1)", null);
        yield $of("STRING_TO_ARRAY('a,\"b\",\\u0001,', ',')", ['a', '"b"', '\\u0001', '']);
        yield $of("STRING_TO_ARRAY('', ',')", []);
        yield $of("STRING_TO_ARRAY(t.none, ',')", null);
        yield $of('STRING_TO_ARRAY(t.s, t.none)', null);
        yield $of("CARDINALITY(STRING_TO_ARRAY(t.s, '.'))", 2);
        yield $of("ARRAY_TO_STRING(ARRAY['a', NULL, 'c'], '|')", 'a|c');
        yield $of("ARRAY_TO_STRING(ARRAY['a', NULL, 'c'], '|', '-')", 'a|-|c');
        yield $of("ARRAY_TO_STRING(ARRAY[1, 20], t.s)", '1ann@mail.com20');
        yield $of("ARRAY_TO_STRING(STRING_TO_ARRAY('', ','), '|')", '');
        yield $of("ARRAY_TO_STRING(STRING_TO_ARRAY(t.none, ','), '|')", null);
        yield $of("CONCAT_WS(' ', 'Ann', t.none, t.n, 'Lee')", 'Ann 2 Lee');
        yield $of("CONCAT_WS(' ', t.none)", '');
        yield $of("CONCAT_WS(t.none, 'a', 'b')", null);
        yield $of("OVERLAY('79161234567' PLACING '*****' FROM 5 FOR 5)", '7916*****67');
        yield $of("OVERLAY(t.s PLACING 'XX' FROM t.n)", 'aXX@mail.com');
        yield $of("OVERLAY('abc' PLACING 'X' FROM 9)", 'abcX');
        yield $of("OVERLAY('abc' PLACING 'X' FROM 2 FOR 0)", 'aXbc');
        yield $of("TRANSLATE('+7 (916) 12', '+ ()', '')", '791612');
        yield $of("TRANSLATE('ab-ba', 'ab', 'ba')", 'ba-ab');
        yield $of("TRANSLATE('xyabc', 'xyabc', 'abcab')", 'abcab');
        yield $of("TRANSLATE('aAa', 'aa', 'bc')", 'bAb');
        yield $of("TRANSLATE(t.none, 'ab', 'ba')", null);
        yield $of("TRANSLATE(t.s, LEFT(t.s, 1), 'b')", 'bnn@mbil.com');
        yield $of("TRANSLATE(t.s, SPLIT_PART(t.s, '@', 1), 'n')", 'n@mnil.com');
        yield $of("TRANSLATE(t.s, t.none, 'n')", null);
        yield $of("TRANSLATE('', t.s, 'n')", '');
        yield $of("INITCAP('ann mARY-lee 1st')", 'Ann Mary-Lee 1st');
        yield $of("INITCAP('')", '');
        yield $of('INITCAP(t.none)', null);
        yield $of("ENCODE(t.body, 'hex')", '0041ff');
        yield $of("ENCODE(t.body, 'base64')", 'AEH/');
        yield $of("ENCODE('Аня', 'hex')", 'd090d0bdd18f');
        yield $of("DECODE('0041 FF', 'hex')", "\0A\xff");
        yield $of("DECODE('AEH/', 'base64') = t.body", true);
        yield $of("OCTET_LENGTH('Аня')", 6);
        yield $of('OCTET_LENGTH(t.body)', 3);
        yield $of('OCTET_LENGTH(t.s)', 12);
    }

    #[TestDox('The same by objects')]
    public function testObjects(): void
    {
        $t = self::table();
        $row = $this->db()->fetchOne((new Rows())->from($t)->select([
            'repeat' => $t->s->left(1)->repeat($t->n),
            'part' => $t->s->splitPart('@', 2),
            'cut' => $t->s->split('.'),
            'joined' => $t->s->split('@')->toString(' at '),
            'ws' => Sql::concatWs('/', $t->s->left(3), $t->none, 'x'),
            'over' => $t->s->overlay('***', 2, 2),
            'letters' => $t->s->translate('n@', 'm '),
            'hex' => $t->body->encode(Encoding::Hex),
            'back' => $t->body->encode(Encoding::Base64)->decode(Encoding::Base64),
            'bytes' => $t->s->octetLength(),
        ]));
        self::assertSame([
            'repeat' => 'aa', 'part' => 'mail.com', 'cut' => ['ann@mail', 'com'], 'joined' => 'ann at mail.com', 'ws' => 'ann/x',
            'over' => 'a***@mail.com', 'letters' => 'amm mail.com', 'hex' => '0041ff', 'back' => "\0A\xff", 'bytes' => 12,
        ], $row);
    }

    #[TestDox('A long list is not cut, in a query and in a change; what is decoded goes into a column of bytes')]
    public function testLong(): void
    {
        $t = self::table();
        $long = implode(',', range(1, 3000));
        $this->db()->execute((new Rows())->from($t)->update($t, ['s' => Sql::value($long)->split(',')->toString(';'), 'body' => Sql::value('00ff')->decode(Encoding::Hex)]));
        self::assertSame(['s' => strtr($long, ',', ';'), 'body' => "\0\xff"], $this->db()->fetchOne((new Rows())->from($t)->select(['s' => $t->s, 'body' => $t->body])));
        self::assertSame($long, $this->db()->fetchValue((new Rows())->from($t)->select(['v' => $t->s->split(';')->toString(',')])));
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
        yield ["SPLIT_PART(t.s, '@', t.n - 2)"];
        yield ["OVERLAY(t.s PLACING 'x' FROM t.n - 2)"];
        yield ["DECODE(t.s, 'hex')"];
        yield ["DECODE('abc', 'hex')"];
        yield ["DECODE(t.s, 'base64')"];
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
        yield ["SPLIT_PART(t.s, '@', 0)", 'there is no part 0'];
        yield ["OVERLAY(t.s PLACING 'x' FROM 0)", 'counted from 1'];
        yield ["ENCODE(t.s, 'escape')", "'hex') or 'base64'"];
        yield ["ARRAY_TO_STRING(ARRAY['a'], ',', t.s)", 'what stands for NULL is written out'];
        yield ["ARRAY_TO_STRING(ARRAY[ARRAY['a']], ',')", 'An array of arrays has no one string'];
        yield ['REPEAT(1 + 1, 2)', 'REPEAT is of texts'];
        yield ["SUBSTRING_INDEX(t.s, ',', 1)", 'Write SPLIT_PART'];
        yield ['HEX(t.s)', "Write ENCODE(x, 'hex')"];
    }

    #[TestDox('A long text is not cut; letters that turn into one another by lists of columns')]
    public function testLongPieces(): void
    {
        $t = self::table();
        $this->db()->execute((new Rows())->from($t)->update($t, ['s' => str_repeat("ann's жук-Ёж\n", 500), 'none' => 'nж']));
        $row = $this->db()->fetchOne((new Rows())->from($t)->select(['words' => $t->s->initcap(), 'letters' => $t->s->translate($t->none, $t->none->reverse())]));
        self::assertSame(['words' => str_repeat("Ann'S Жук-Ёж\n", 500), 'letters' => str_repeat("aжж's nук-Ёn\n", 500)], $row);
    }

    private function db(): Connection
    {
        return $this->db ?? self::fail('No database.');
    }

    /**
     * @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, s: Column<\EugeneErg\Preparer\Type\StringType>, n: Column<\EugeneErg\Preparer\Type\NumericType>,
     *     none: Column<\EugeneErg\Preparer\Type\StringType>, body: Column<\EugeneErg\Preparer\Type\StringType>}>
     */
    private static function table(): Table
    {
        static $table = null;

        return $table ??= new Table('str_rows', columns: [
            'id' => Column::integer()->primaryKey(),
            's' => Column::text(),
            'n' => Column::integer(),
            'none' => Column::text()->nullable(),
            'body' => Column::bytes(),
        ]);
    }
}
