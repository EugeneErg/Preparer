<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\Index;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\ArrayType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** INCLUDE and indexes of what is inside arrays and JSON (docs/ddl.md): made, read back, and used by the conditions they are for. */
abstract class IndexesResultsTestCase extends TestCase
{
    private Connection $db;

    private PDO $pdo;

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db = new Connection($this->pdo);
        $this->db->execute(new DropTable([new Table('ix_posts')], ifExists: true));
    }

    protected function tearDown(): void
    {
        $this->db->execute(new DropTable([new Table('ix_posts')], ifExists: true));
    }

    /**
     * @param array<string, Index> $indexes
     * @return Table<array{id: Column<NumericType>, user_id: Column<NumericType>, title: Column<StringType>, tags: Column<ArrayType<StringType>>, nums: Column<ArrayType<NumericType>>, data: Column<JsonType>}>
     */
    private static function posts(array $indexes): Table
    {
        return new Table('ix_posts', columns: [
            'id' => Column::integer()->primaryKey(),
            'user_id' => Column::integer()->nullable(),
            'title' => Column::varchar(20)->nullable(),
            'tags' => Column::array(Column::varchar(20))->nullable(),
            'nums' => Column::array(Column::integer())->nullable(),
            'data' => Column::json()->nullable(),
        ], indexes: $indexes);
    }

    private function isMySql(): bool
    {
        return $this->db->family() === 'mysql';
    }

    /** @return array<string, CreateIndex> */
    private function read(): array
    {
        $read = [];

        foreach ($this->db->schema()->indexes('ix_posts') as $index) {
            self::assertInstanceOf(CreateIndex::class, $index);
            $read[$index->name] = $index;
        }

        return $read;
    }

    private function plan(SelectQuery $query): string
    {
        $compiled = $this->db->compile($query);
        $this->isMySql() || $this->pdo->exec('SET enable_seqscan = off');
        $sql = $compiled->sql;

        foreach ($compiled->params as $value) {
            assert(is_scalar($value));
            $sql = (string) preg_replace('/\?/', addcslashes(is_string($value) ? $this->pdo->quote($value) : (string) $value, '\\$'), $sql, 1);
        }

        $rows = $this->pdo->query('EXPLAIN ' . $sql);
        assert($rows !== false);

        return (string) json_encode($rows->fetchAll(PDO::FETCH_ASSOC));
    }

    #[TestDox('INCLUDE: columns beside those of the index; of a unique one PostgreSQL alone')]
    public function testInclude(): void
    {
        $posts = self::posts(['user' => Index::on('user_id')->include('title', 'id')]);
        $this->db->execute(new CreateTable($posts));
        $index = $this->read()['ix_posts_user_idx'];
        self::assertSame($this->isMySql() ? [3, []] : [1, ['title', 'id']], [count($index->parts), $index->include]);

        $this->db->execute(Sql::statement('CREATE INDEX ix_more ON ix_posts (title) INCLUDE (user_id)'));
        self::assertCount(2, $this->read());

        if ($this->isMySql()) {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('INCLUDE of a unique index');
        }

        $this->db->execute(new AlterTable($posts, indexes: ['one' => Index::on('title')->unique()->include('user_id')]));
        self::assertTrue($this->read()['ix_posts_one_idx']->unique);
    }

    #[TestDox('gin(): an index of arrays, read back, and has(), contains(), overlaps() find by it')]
    public function testInside(): void
    {
        $posts = self::posts(['tags' => Index::on('tags')->gin(), 'nums' => Index::on('nums')->gin()]);
        $this->db->execute(new CreateTable($posts));

        for ($from = 1; $from <= 1000; $from += 100) {
            $rows = implode(', ', array_map(static fn (int $i): string => sprintf("(%d, ARRAY['t%d', 'u%d'], ARRAY[%d, %d])", $i, $i % 100, $i, $i % 100, -$i), range($from, $from + 99)));
            $this->db->execute(Sql::statement("INSERT INTO {$posts} (id, tags, nums) VALUES $rows")); // @phpstan-ignore preparer.rawInterpolation (numbers made here)
        }

        $analyzed = $this->pdo->query($this->isMySql() ? 'ANALYZE TABLE ix_posts' : 'ANALYZE ix_posts');
        self::assertNotFalse($analyzed);
        $analyzed->fetchAll();

        foreach ([
            [$posts->tags->has('t5'), 'ix_posts_tags_idx', 10],
            [$posts->tags->contains(['t5', 'u105']), 'ix_posts_tags_idx', 1],
            [$posts->tags->overlaps(['t5', 't6']), 'ix_posts_tags_idx', 20],
            [$posts->nums->has(7), 'ix_posts_nums_idx', 10],
            [$posts->nums->has(99999999999), 'ix_posts_nums_idx', 0], // more than the column's type holds
            [$posts->nums->contains([7, -7]), 'ix_posts_nums_idx', 1],
            [$posts->nums->overlaps([7, -8]), 'ix_posts_nums_idx', 11],
        ] as $i => [$condition, $name, $count]) {
            $query = (new Rows())->from($posts)->where($condition)->select(['id' => $posts->id]);
            self::assertStringContainsString($name, $this->plan($query), (string) $i);
            self::assertCount($count, $this->db->fetchAll($query), (string) $i);
        }

        $index = $this->read()['ix_posts_nums_idx'];
        self::assertTrue($index->gin);
        self::assertEquals([$index->table->__get('nums')], $index->parts);
        // made anew as it was read
        $this->db->execute(Sql::statement('ALTER TABLE ix_posts DROP INDEX ix_posts_nums_idx'));
        $this->db->execute($index);
        self::assertCount(2, $this->read());
    }

    #[TestDox('A condition that finds by an index chooses the same rows as one that does not: NULLs, empty arrays, NOT, OR')]
    public function testSameRows(): void
    {
        $posts = self::posts([]);
        $this->db->execute(new CreateTable($posts));
        $arrays = [null, [], ['a'], ['a', 'b'], ['a', null], [null], ['A'], ['b', 'a', 'a'], ['é'], ['a '], ['1']];

        foreach ($arrays as $i => $tags) {
            $this->db->execute((new Rows())->insert($posts, ['id' => $i, 'tags' => $tags, 'nums' => $tags === null ? null : array_map(static fn (?string $s): ?int => $s === null ? null : ord($s), $tags)]));
        }

        foreach (array_filter($arrays, static fn (?array $a): bool => $a !== null) as $given) {
            $numbers = array_map(static fn (?string $s): ?int => $s === null ? null : ord($s), $given);

            foreach ([
                [$posts->tags->contains($given), $given, 'contains'],
                [$posts->tags->overlaps($given), $given, 'overlaps'],
                [$posts->nums->contains($numbers), $given, 'contains'],
                [$posts->nums->overlaps($numbers), $given, 'overlaps'],
                ...(($given[0] ?? null) === null ? [] : [[$posts->tags->has($given[0]), $given, 'has'], [$posts->nums->has(ord($given[0])), $given, 'has']]),
            ] as [$condition, $of, $which]) {
                $all = $this->db->fetchAll((new Rows())->from($posts)->select(['id' => $posts->id, 'is' => $condition]));
                $ids = static fn (array $rows): array => (static function (array $ids): array {
                    sort($ids);

                    return $ids;
                })(array_column($rows, 'id'));
                $message = $which . ' ' . json_encode($of);
                self::assertSame(
                    $ids(array_filter($all, static fn (array $r): bool => $r['is'] === true)),
                    $ids($this->db->fetchAll((new Rows())->from($posts)->where($condition)->select(['id' => $posts->id]))),
                    $message,
                );
                self::assertSame(
                    $ids(array_filter($all, static fn (array $r): bool => $r['is'] === false)),
                    $ids($this->db->fetchAll((new Rows())->from($posts)->where($condition->not())->select(['id' => $posts->id]))),
                    'not ' . $message,
                );
                self::assertSame(
                    $ids(array_filter($all, static fn (array $r): bool => $r['is'] === true || $r['id'] === 3)),
                    $ids($this->db->fetchAll((new Rows())->from($posts)->where($condition->or($posts->id->equals(3)))->select(['id' => $posts->id]))),
                    'or ' . $message,
                );
            }
        }
    }

    #[TestDox('gin() of JSON: PostgreSQL; of a list within it, MySQL refuses')]
    public function testJson(): void
    {
        $posts = self::posts(['data' => Index::on('data')->gin()]);

        if ($this->isMySql()) {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('gin() in MySQL is of a described column');
        }

        $this->db->execute(new CreateTable($posts));
        $this->db->execute((new Rows())->insert($posts, ['id' => 1, 'data' => '{"tags": ["a"], "n": 1}']));
        $query = Sql::select("SELECT p.id FROM {$posts} p WHERE p.data @> CAST('{\"tags\": [\"a\"]}' AS jsonb)");
        self::assertStringContainsString('ix_posts_data_idx', $this->plan($query));
        self::assertSame([['id' => 1]], $this->db->fetchAll($query));
        self::assertTrue($this->read()['ix_posts_data_idx']->gin);
    }
}
