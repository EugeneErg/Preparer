<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Full-text search (docs/search.md): PostgreSQL to_tsvector('simple') @@ …, MySQL MATCH … AGAINST in
 * boolean mode on a FULLTEXT index — the same rows.
 */
abstract class SearchResultsTestCase extends TestCase
{
    private ?Connection $db = null;

    private string $driver = '';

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
        $this->driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->db = new Connection($pdo);
    }

    private function db(): Connection
    {
        return $this->db ?? throw new \LogicException('No connection.');
    }

    private function docs(): Table
    {
        $t = new Table('s_docs', columns: ['id' => Column::integer()->primaryKey(), 'body' => Column::text()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new CreateIndex('s_docs_body', $t, [$t->body], fulltext: true));
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'body' => 'Серый кот спит'],
            ['id' => 2, 'body' => 'чёрный кот и собака'],
            ['id' => 3, 'body' => 'серая мышь'],
            ['id' => 4, 'body' => 'the cat is on the mat'],
            ['id' => 5, 'body' => 'кот-баюн'],
            ['id' => 6, 'body' => null],
            ['id' => 7, 'body' => 'кот серый, а не чёрный'],
        )));

        return $t;
    }

    /** @return list<int> */
    private function found(Table $t, string $search): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->db()->fetchAll((new SelectQuery())->from($t)->where($t->getString('body')->search($search))->orderBy($t->id)->select(['id' => $t->id])),
        );
    }

    #[TestDox('search: words all needed, "a phrase", -word, or; case does not count; NULL text has no words; the same rows in both databases')]
    public function testSearch(): void
    {
        $t = $this->docs();

        self::assertSame([
            'серый кот' => [1, 7],
            'СЕРЫЙ КОТ' => [1, 7],
            '"серый кот"' => [1],
            '"кот серый"' => [7],
            'кот -собака' => [1, 5, 7],
            'кот -"серый кот"' => [2, 5, 7],
            'серый кот or мышь' => [1, 3, 7],
            'мышь or кот -чёрный' => [1, 3, 5],
            'баюн' => [5],
            'кот-баюн' => [5],
            'the cat' => [4],
            'mat or мышь' => [3, 4],
            '-кот' => [3, 4],
            '-кот or мышь' => [3, 4],
            'спит or -кот' => [1, 3, 4],
            'серая' => [3],
            '' => [],
            '"" -' => [],
            'or' => [],
        ], array_combine(
            $keys = ['серый кот', 'СЕРЫЙ КОТ', '"серый кот"', '"кот серый"', 'кот -собака', 'кот -"серый кот"', 'серый кот or мышь', 'мышь or кот -чёрный', 'баюн', 'кот-баюн', 'the cat',
                'mat or мышь', '-кот', '-кот or мышь', 'спит or -кот', 'серая', '', '"" -', 'or'],
            array_map(fn (string $s): array => $this->found($t, $s), $keys),
        ));

        // as a value: false for NULL text, so NOT finds it
        self::assertSame(
            [[1, true], [2, false], [3, false], [4, false], [5, false], [6, false], [7, true]],
            array_map(static fn (array $r): array => [(int) $r['id'], (bool) $r['found']], $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->id)->select(['id' => $t->id, 'found' => $t->getString('body')->search('серый кот')]))),
        );
        self::assertSame([[2], [3], [4], [5], [6]], array_map(
            static fn (array $r): array => [(int) $r['id']],
            $this->db()->fetchAll((new SelectQuery())->from($t)->where($t->getString('body')->search('серый кот')->not())->orderBy($t->id)->select(['id' => $t->id])),
        ));
    }

    #[TestDox('search in the string syntax: to_tsvector(\'simple\', text) @@ websearch_to_tsquery(\'simple\', \'…\'); without \'simple\' it is refused')]
    public function testSyntax(): void
    {
        $t = $this->docs();

        self::assertSame([['id' => 1], ['id' => 5], ['id' => 7]], array_map(
            static fn (array $r): array => ['id' => (int) $r['id']],
            $this->db()->fetchAll(Sql::select("SELECT id FROM {$t} WHERE to_tsvector('simple', body) @@ websearch_to_tsquery('simple', :q) ORDER BY id", ['q' => 'кот -собака'])),
        ));

        $this->expectExceptionMessage("to_tsvector('simple', …)");
        Sql::select("SELECT id FROM {$t} WHERE to_tsvector(body) @@ websearch_to_tsquery('simple', 'кот')");
    }

    #[TestDox('a full-text index is read back as ours, and made again from the string syntax')]
    public function testIndex(): void
    {
        $t = $this->docs();
        $indexes = $this->db()->schema()->indexes('s_docs');

        self::assertCount(1, $indexes);
        self::assertInstanceOf(CreateIndex::class, $indexes[0]);
        self::assertTrue($indexes[0]->fulltext);
        self::assertSame('s_docs_body', $indexes[0]->name);

        $this->db()->execute(Sql::statement("DROP INDEX s_docs_body ON {$t}"));
        $this->db()->execute(Sql::statement("CREATE INDEX s_docs_body ON {$t} USING gin (to_tsvector('simple', body))"));
        self::assertSame([1, 7], $this->found($t, 'серый кот'));
        $again = $this->db()->schema()->indexes('s_docs')[0] ?? null;
        self::assertInstanceOf(CreateIndex::class, $again);
        self::assertTrue($again->fulltext);
    }

    #[TestDox('a word the MySQL index does not keep (shorter than innodb_ft_min_token_size) is refused there; PostgreSQL finds it')]
    public function testShortWords(): void
    {
        $t = $this->docs();

        if ($this->driver === 'pgsql') {
            self::assertSame([2], $this->found($t, 'кот и собака'));

            return;
        }

        $this->expectException(PlacementException::class);
        $this->expectExceptionMessage('"и" would never be found');
        $this->found($t, 'кот и собака');
    }
}
