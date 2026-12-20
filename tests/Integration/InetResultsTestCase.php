<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Database\QueryException;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Inet;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Network addresses (docs/inet.md): PostgreSQL's inet and cidr, VARBINARY(17) of ours in MySQL — the same answers.
 */
abstract class InetResultsTestCase extends TestCase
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

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function show(array $rows): array
    {
        return array_map(static fn (array $row): array => array_map(static fn (mixed $v): mixed => $v instanceof Inet ? (string) $v : $v, $row), $rows);
    }

    #[TestDox('inet and cidr: IPv4 and IPv6, with a mask or not, in one column; inside a network, overlaps, host, masklen, family, =, sorting; a cidr with bits past its mask fails')]
    public function testAddresses(): void
    {
        $t = new Table('i_rows', columns: ['id' => Column::integer()->primaryKey(), 'ip' => Column::inet()->nullable(), 'net' => Column::cidr()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'ip' => Inet::of('192.168.1.5/24'), 'net' => Inet::of('192.168.1.0/24')],
            ['id' => 2, 'ip' => Inet::of('10.0.0.10'), 'net' => Inet::of('10.0.0.0/8')],
            ['id' => 3, 'ip' => Inet::of('2001:0DB8::1'), 'net' => Inet::of('2001:db8::/32')],
            ['id' => 4, 'ip' => Inet::of('10.0.0.9'), 'net' => null],
        )));

        self::assertSame([
            ['ip' => '192.168.1.5/24', 'net' => '192.168.1.0/24', 'within' => false, 'in 10/8' => false, 'holds' => false, 'overlaps' => true, 'host' => '192.168.1.5', 'masklen' => 24, 'family' => 4, 'same' => false],
            ['ip' => '10.0.0.10', 'net' => '10.0.0.0/8', 'within' => true, 'in 10/8' => true, 'holds' => true, 'overlaps' => false, 'host' => '10.0.0.10', 'masklen' => 32, 'family' => 4, 'same' => true],
            ['ip' => '2001:db8::1', 'net' => '2001:db8::/32', 'within' => true, 'in 10/8' => false, 'holds' => false, 'overlaps' => false, 'host' => '2001:db8::1', 'masklen' => 128, 'family' => 6, 'same' => false],
            ['ip' => '10.0.0.9', 'net' => null, 'within' => null, 'in 10/8' => true, 'holds' => null, 'overlaps' => false, 'host' => '10.0.0.9', 'masklen' => 32, 'family' => 4, 'same' => false],
        ], self::show($this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->id)->select([
            'ip' => $t->ip, 'net' => $t->net, 'within' => $t->ip->within($t->net), 'in 10/8' => $t->ip->within('10.0.0.0/8'), 'holds' => $t->net->containsOrEquals('10.0.0.0/8'),
            'overlaps' => $t->ip->overlaps('192.168.0.0/16'), 'host' => $t->ip->host(), 'masklen' => $t->ip->masklen(), 'family' => $t->ip->family(),
            'same' => $t->ip->equals(Inet::of('10.0.0.10/32')),
        ]))));

        // IPv4 first; 10.0.0.9 before 10.0.0.10 — as numbers, not as text
        self::assertSame([['id' => 4], ['id' => 2], ['id' => 1], ['id' => 3]], $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->ip)->select(['id' => $t->id])));

        $columns = $this->db()->schema()->table('i_rows')?->getColumns() ?? [];
        self::assertSame([TypeKind::Inet, TypeKind::Cidr], [$columns['ip']->type->kind, $columns['net']->type->kind]);

        foreach ([
            'invalid cidr value' => fn () => $this->db()->execute(new InsertQuery($t, new Values(['id' => 9, 'ip' => null, 'net' => Inet::of('10.0.0.1/8')]))),
            'invalid input syntax for type inet' => fn () => $this->db()->fetchAll(Sql::select("SELECT CAST('300.1.1.1' AS inet) AS x")),
        ] as $message => $run) {
            try {
                $run();
                self::fail("No error: $message.");
            } catch (QueryException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('Addresses in the string syntax: inet and cidr in CREATE TABLE, CAST(… AS inet) of text, <<, <<=, >>, >>=, &&, host, masklen, family')]
    public function testStringSyntax(): void
    {
        $this->db()->execute(Sql::statement('DROP TABLE IF EXISTS i_text'));
        $this->db()->execute(Sql::statement('CREATE TABLE i_text (id integer NOT NULL, ip inet NULL, net cidr NULL, txt varchar(45) NULL)'));
        $t = $this->db()->schema()->table('i_text') ?? throw new \LogicException('No table.');
        $this->db()->execute(Sql::statement("INSERT INTO {$t} (id, ip, net, txt) VALUES (1, CAST('192.168.1.5/24' AS inet), CAST('192.168.0.0/16' AS inet), '10.1.2.3'), (2, CAST('::1' AS inet), NULL, '2001:db8::5')"));

        self::assertSame([
            ['id' => 1, 'ip' => '192.168.1.5/24', 'a' => true, 'b' => true, 'c' => true, 'd' => true, 'e' => true, 'h' => '192.168.1.5', 'm' => 24, 'f' => 4, 'g' => true, 'q' => true],
            ['id' => 2, 'ip' => '::1', 'a' => null, 'b' => false, 'c' => null, 'd' => null, 'e' => false, 'h' => '::1', 'm' => 128, 'f' => 6, 'g' => false, 'q' => false],
        ], self::show($this->db()->fetchAll(Sql::select("SELECT {$t}.id, {$t}.ip, {$t}.ip << {$t}.net AS a, {$t}.ip <<= '192.168.1.0/24' AS b, {$t}.net >> {$t}.ip AS c,
            {$t}.net >>= '192.168.0.0/16' AS d, {$t}.ip && '192.0.0.0/8' AS e, host({$t}.ip) AS h, masklen({$t}.ip) AS m, family({$t}.ip) AS f,
            CAST({$t}.txt AS inet) << '10.0.0.0/8' AS g, {$t}.ip = '192.168.1.5/24' AS q FROM {$t} ORDER BY {$t}.ip"))));
    }
}
