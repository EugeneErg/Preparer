<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Parts of JSON taken away, counted, named and gone through as rows, the same in both databases (docs/functions.md). */
abstract class JsonPartsResultsTestCase extends TestCase
{
    private const DATA = '{"vip": true, "to": {"city": "Haifa", "zip": "5", "0": 1}, "tags": ["a", "b", "c"], "a.\"b": null}';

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
        $this->db->execute((new Rows())->insert($t, ['id' => 1, 'data' => self::DATA, 'prices' => Sql::json(['tea' => 5, 'milk' => 2.50, 'a' => null]), 'key' => 'zip', 'n' => 1]));
        $this->db->execute((new Rows())->insert($t, ['id' => 2, 'data' => null, 'prices' => '{}', 'key' => 'vip', 'n' => -1]));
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
        $found = $this->db()->fetchValue(Sql::select("SELECT $value AS v FROM {$t} t WHERE t.id = 1")); // @phpstan-ignore preparer.rawInterpolation (the test passes strings through)
        self::assertEquals($expected, is_string($found) && str_contains('{[', $found[0] ?? '-') ? json_decode($found, true) : $found);
    }

    /** @return iterable<array{string, mixed}> */
    public static function values(): iterable
    {
        $all = json_decode(self::DATA, true);
        $to = ['city' => 'Haifa', 'zip' => '5', '0' => 1];

        yield ["JSON_REMOVE(t.data, '$.vip')", array_diff_key($all, ['vip' => 1])];
        yield ["JSON_REMOVE(t.data, '$.to.zip')", ['to' => array_diff_key($to, ['zip' => 1])] + $all];
        yield ["JSON_REMOVE(t.data, '$.tags[0]')", ['tags' => ['b', 'c']] + $all];
        yield ["JSON_REMOVE(t.data, '$.tags[9]')", $all];
        yield ["JSON_REMOVE(t.data, '$.none.zip')", $all];
        yield ["JSON_REMOVE(t.data, '$.vip.zip')", $all];
        yield ["JSON_REMOVE(t.data, '$.tags.zip')", $all];
        yield ["JSON_REMOVE(t.data -> 'tags', '$[1]')", ['a', 'c']];
        yield ["JSON_REMOVE(t.data -> 'none', '$.a')", null];
        yield ["JSON_ARRAY_LENGTH(t.data -> 'tags')", 3];
        yield ["JSON_ARRAY_LENGTH(CAST('[]' AS jsonb))", 0];
        yield ["JSON_ARRAY_LENGTH(t.data -> 'none')", null];
        yield ['JSON_KEYS(t.data)', ['to', 'vip', 'a."b', 'tags']];
        yield ["JSON_KEYS(CAST('{}' AS jsonb))", []];
        yield ["JSON_KEYS(t.data -> 'none')", null];
        yield ["'vip' = ANY (JSON_KEYS(t.data))", true];
        yield ["ARRAY_TO_STRING(JSON_KEYS(t.data -> 'to'), ',')", '0,zip,city'];
    }

    #[TestDox('By objects: the way is counted, what was described is so still; below 0 and another kind on the way are nothing')]
    public function testObjects(): void
    {
        $t = self::table();
        $row = $this->db()->fetchOne((new Rows())->from($t)->where($t->id->equals(1))->select([
            'counted' => $t->data->remove('to', $t->key)->get('to')->keys(),
            'element' => $t->data->remove('tags', $t->n)->get('tags')->length(),
            'below' => $t->data->remove('tags', $t->n->minus(2))->get('tags')->length(),
            'number' => $t->data->remove('to', 0)->get('to')->keys(),
            'name' => $t->data->remove('to', '0')->get('to')->keys(),
            'quoted' => $t->data->remove('a."b')->keys(),
            'city' => $t->data->remove('vip')->to->city,
        ]));
        self::assertSame(
            ['counted' => ['0', 'city'], 'element' => 2, 'below' => 3, 'number' => ['0', 'zip', 'city'], 'name' => ['zip', 'city'], 'quoted' => ['to', 'vip', 'tags'], 'city' => 'Haifa'],
            $row,
        );

        $this->db()->execute((new Rows())->from($t)->update($t, ['data' => $t->data->remove('to')->remove('tags')->remove('a."b')]));
        self::assertEquals(['{"vip": true}', null], array_column($this->db()->fetchAll((new Rows())->from($t)->orderBy($t->id)->select(['v' => $t->data])), 'v'));
    }

    #[TestDox('Members as rows: by objects and by a string, joined to the row they are of; an empty object has none')]
    public function testMembers(): void
    {
        $t = self::table();
        $m = Unnest::members($t->prices);
        $expected = [['id' => 1, 'name' => 'a', 'price' => null, 'n' => 1], ['id' => 1, 'name' => 'tea', 'price' => 5.0, 'n' => 2], ['id' => 1, 'name' => 'milk', 'price' => 2.5, 'n' => 3]];
        $float = static fn (array $rows): array => array_map(static fn (array $r): array => ['price' => is_numeric($r['price'] ?? null) ? (float) $r['price'] : null] + $r, $rows);
        $price = $m->value()->path()->value(\EugeneErg\Preparer\Enum\SqlType::Numeric);

        self::assertEquals($expected, $float($this->db()->fetchAll((new Rows())->from($t)->from($m)->orderBy($m->ordinality())
            ->select(['id' => $t->id, 'name' => $m->key(), 'price' => $price, 'n' => $m->ordinality()]))));
        self::assertEquals($expected, $float($this->db()->fetchAll(Sql::select("SELECT t.id, m.key AS name, JSON_VALUE(m.value, '$' RETURNING numeric ERROR ON ERROR) AS price, m.ordinality AS n
            FROM {$t} t, JSON_EACH(t.prices) AS m ORDER BY m.ordinality"))));
        self::assertEquals($expected, $float($this->db()->fetchAll(Sql::select("SELECT t.id, p.good AS name, JSON_VALUE(p.price, '$' RETURNING numeric ERROR ON ERROR) AS price, p.i AS n
            FROM {$t} t JOIN JSON_EACH(t.prices) WITH ORDINALITY AS p (good, price, i) ORDER BY p.i"))));
        self::assertSame(2, $this->db()->fetchValue(Sql::select("SELECT COUNT(*) AS n FROM {$t} t LEFT JOIN JSON_EACH(t.prices) AS m ON m.key = 'tea'")));

        $this->expectException(InvalidArgumentException::class);
        Unnest::of($t->prices->keys())->key();
    }

    #[DataProvider('nulls')]
    #[TestDox('Members that are null taken away at any depth: $json')]
    public function testStripNulls(string $json, string $expected): void
    {
        $t = self::table();
        $this->db()->execute((new Rows())->from($t)->update($t, ['prices' => $json]));
        self::assertEquals(json_decode($expected), json_decode((string) $this->text($this->db()->fetchValue((new Rows())->from($t)->where($t->id->equals(1))->select(['v' => $t->prices->stripNulls()])))));
    }

    /** @return iterable<array{string, string}> */
    public static function nulls(): iterable
    {
        yield ['{"a": 1, "b": null, "c": {"d": null}}', '{"a": 1, "c": {}}'];
        yield ['{"a": [null, {"b": null, "c": 1}, {"d": null}], "e": null}', '{"a": [null, {"c": 1}, {}]}'];
        yield ['[{"a\\": null, \\"": null, "b": "x\\": null, "}]', '[{"b": "x\\": null, "}]'];
        yield ['{"b": ": null", "c": [{"a": ", }", "z": null}]}', '{"b": ": null", "c": [{"a": ", }"}]}'];
        yield ['null', 'null'];
        yield ['"a: null"', '"a: null"'];
    }

    #[TestDox('A number MySQL would read back otherwise is kept or fails, never changed')]
    public function testDigits(): void
    {
        $t = self::table();
        $this->db()->execute((new Rows())->from($t)->update($t, ['prices' => Sql::expr("CAST('{\"a\": 1.50, \"b\": null}' AS jsonb)"), 'data' => Sql::expr("CAST('{\"x\": [{\"a\": 1.50, \"b\": null}]}' AS jsonb)")]));
        self::assertSame('{"a": 1.50}', $this->db()->fetchValue((new Rows())->from($t)->where($t->id->equals(1))->select(['v' => $t->prices->stripNulls()])));

        if ($this->db()->family() === 'mysql') {
            $this->expectException(QueryException::class);
            $this->expectExceptionMessage('would lose its digits');
        }

        self::assertSame('{"x": [{"a": 1.50}]}', $this->db()->fetchValue((new Rows())->from($t)->where($t->id->equals(1))->select(['v' => $t->data->stripNulls()])));
    }

    private function text(mixed $value): ?string
    {
        return $value === null || is_string($value) ? $value : self::fail('Not a text.');
    }

    #[DataProvider('wrong')]
    #[TestDox('JSON of another kind fails: $value')]
    public function testWrong(string $value): void
    {
        $t = self::table();
        $query = Sql::select("SELECT $value AS v FROM {$t} t WHERE t.id = 1"); // @phpstan-ignore preparer.rawInterpolation (the test passes strings through)
        $this->expectException(QueryException::class);
        $this->db()->fetchValue($query);
    }

    /** @return iterable<array{string}> */
    public static function wrong(): iterable
    {
        yield ['JSON_ARRAY_LENGTH(t.data)'];
        yield ["JSON_ARRAY_LENGTH(t.data -> 'vip')"];
        yield ["JSON_KEYS(t.data -> 'tags')"];
        yield ["JSON_KEYS(t.data -> 'a.\"b')"];
        yield ["JSON_REMOVE(t.data -> 'vip', '$.a')"];
        yield ["JSON_REMOVE(t.data, '$[0]')"];
        yield ["JSON_REMOVE(t.data -> 'tags', '$.a')"];
    }

    #[DataProvider('refused')]
    #[TestDox('Refused when it is read: $sql')]
    public function testRefused(string $sql, string $message): void
    {
        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage($message);
        Sql::select($sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
    }

    /** @return iterable<array{string, string}> */
    public static function refused(): iterable
    {
        yield ["SELECT JSON_REMOVE(t.a, '$') AS v FROM t", 'takes one member or element'];
        yield ["SELECT JSON_REMOVE(t.a, '$.b[*]') AS v FROM t", 'takes one member or element'];
        yield ['SELECT JSON_LENGTH(t.a) AS v FROM t', 'Write JSON_ARRAY_LENGTH(json)'];
        yield ['SELECT JSONB_OBJECT_KEYS(t.a) AS v FROM t', 'Write JSON_KEYS(json)'];
        yield ['SELECT m.key FROM t, JSON_EACH(t.a) AS m (k)', 'JSON_EACH names 2 columns'];
    }

    private function db(): Connection
    {
        return $this->db ?? self::fail('No database.');
    }

    /**
     * @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, data: Column<\EugeneErg\Preparer\Type\JsonType<array{vip: Column<\EugeneErg\Preparer\Type\BooleanType>,
     *     to: Column<\EugeneErg\Preparer\Type\JsonType<array{city: Column<\EugeneErg\Preparer\Type\StringType>, zip: Column<\EugeneErg\Preparer\Type\StringType>}>>, tags: Column<\EugeneErg\Preparer\Type\ArrayType<\EugeneErg\Preparer\Type\StringType>>}>>,
     *     prices: Column<\EugeneErg\Preparer\Type\JsonType>, key: Column<\EugeneErg\Preparer\Type\StringType>, n: Column<\EugeneErg\Preparer\Type\NumericType>}>
     */
    private static function table(): Table
    {
        static $table = null;

        return $table ??= new Table('parts_rows', columns: [
            'id' => Column::integer()->primaryKey(),
            'data' => Column::json(['vip' => Column::boolean(), 'to' => Column::json(['city' => Column::text(), 'zip' => Column::text()]), 'tags' => Column::array(Column::text())])->nullable(),
            'prices' => Column::json(),
            'key' => Column::text(),
            'n' => Column::integer(),
        ]);
    }
}
