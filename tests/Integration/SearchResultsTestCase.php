<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Connection;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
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

    private const EXPECTED = [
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
    ];

    /** @return array<string, list<int>> */
    private function all(Table $t): array
    {
        $found = [];

        foreach (array_keys(self::EXPECTED) as $search) {
            $found[$search] = $this->found($t, $search);
        }

        return $found;
    }

    /** @return list<int> */
    private function found(Table $t, string $search): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($t->getString('body')->search($search))->orderBy($t->id))),
        );
    }

    #[TestDox('search: words all needed, "a phrase", -word, or; case does not count; NULL text has no words; the same rows in both databases')]
    public function testSearch(): void
    {
        $t = $this->docs();

        self::assertSame(self::EXPECTED, $this->all($t));

        // as a value: false for NULL text, so NOT finds it
        self::assertSame(
            [[1, true], [2, false], [3, false], [4, false], [5, false], [6, false], [7, true]],
            array_map(static fn (array $r): array => [(int) $r['id'], (bool) $r['found']], $this->db()->fetchAll(new SelectQuery(['id' => $t->id, 'found' => $t->getString('body')->search('серый кот')], (new Rows())->from($t)->orderBy($t->id)))),
        );
        self::assertSame([[2], [3], [4], [5], [6]], array_map(
            static fn (array $r): array => [(int) $r['id']],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($t->getString('body')->search('серый кот')->not())->orderBy($t->id))),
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

    #[TestDox('in a transaction the search finds its own rows not yet committed (MySQL: by the text itself, not the index); the same answers there')]
    public function testTransaction(): void
    {
        $t = $this->docs();
        $outside = $this->db()->compile(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($t->getString('body')->search('ёжик'))));

        $db = $this->db();
        $db->begin();

        try {
            self::assertSame(self::EXPECTED, $this->all($t));
            $db->execute(new InsertQuery($t, new Values(['id' => 8, 'body' => 'Ёжик под туманом'], ['id' => 9, 'body' => 'ёжики'])));
            self::assertSame([8], $this->found($t, 'ёжик'));
            self::assertSame([8], $this->found($t, '"ЁЖИК ПОД туманом"'));
            self::assertSame([3, 4, 9], $this->found($t, '-кот -ёжик'));

            if ($this->driver === 'mysql') {
                try {
                    $db->fetchAll($outside);
                    self::fail('compiled outside the transaction');
                } catch (\LogicException $e) {
                    self::assertStringContainsString('compiled outside a transaction', $e->getMessage());
                }
            }

        } finally {
            $db->rollBack();
        }

        self::assertSame([], $this->found($t, 'ёжик'));
    }

    #[TestDox('search in a language: word forms and stop words of PostgreSQL\'s configuration, its own index; E15 in MySQL')]
    public function testLanguage(): void
    {
        $t = $this->docs();
        $search = static fn (string $text): SelectQuery => new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($t->getString('body')->search($text, 'russian'))->orderBy($t->id));

        if ($this->driver === 'mysql') {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage("word forms of a language are PostgreSQL's alone");
            $this->db()->fetchAll($search('коты'));
        }

        $this->db()->execute(new CreateIndex('s_docs_ru', $t, [$t->body], fulltext: 'russian'));
        $ids = fn (string $text): array => array_map(static fn (array $r): int => (int) $r['id'], $this->db()->fetchAll($search($text)));

        self::assertSame([1, 2, 5, 7], $ids('коты'));
        self::assertSame([1, 7], $ids('серые коты'));
        self::assertSame([1, 3, 7], $ids('серого'));
        self::assertSame([2], $ids('кот и собаки'));
        self::assertSame([1, 2, 5, 7], $ids('кот -мышами'));
        self::assertSame([], $this->found($t, 'коты'));

        $russian = array_values(array_filter($this->db()->schema()->indexes('s_docs'), static fn ($i): bool => $i instanceof CreateIndex && $i->name === 's_docs_ru'));
        self::assertInstanceOf(CreateIndex::class, $russian[0] ?? null);
        self::assertSame('russian', $russian[0]->fulltext);
        self::assertSame([['id' => 1], ['id' => 7]], array_map(
            static fn (array $r): array => ['id' => (int) $r['id']],
            $this->db()->fetchAll(Sql::select("SELECT id FROM {$t} WHERE to_tsvector('russian', body) @@ websearch_to_tsquery('russian', 'серые коты') ORDER BY id")),
        ));
    }

    #[TestDox('occurrences(): how many times the needed words and phrases are in the text, the same in both; searchRank(): PostgreSQL\'s ts_rank, E15 in MySQL')]
    public function testScores(): void
    {
        $t = $this->docs();
        $this->db()->execute(new InsertQuery($t, new Values(['id' => 8, 'body' => 'Кот кот КОТ, котёнок'], ['id' => 9, 'body' => "серый кот\u{E000}, серый   кот и собака"])));
        $body = $t->getString('body');

        self::assertSame(
            [[1, 1, 1], [2, 1, 1], [3, 0, 0], [4, 0, 0], [5, 1, 0], [6, 0, 0], [7, 1, 0], [8, 3, 0], [9, 2, 3]],
            array_map(static fn (array $r): array => [(int) $r['id'], (int) $r['cat'], (int) $r['phrase']], $this->db()->fetchAll(new SelectQuery([
                'id' => $t->id, 'cat' => $body->occurrences('кот'), 'phrase' => $body->occurrences('"серый кот" or собака -мышь'),
            ], (new Rows())->from($t)->orderBy($t->id)))),
        );
        // what search() found, the most mentions first
        self::assertSame([8, 9, 1, 2, 5, 7], array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($body->search('кот'))->orderBy($body->occurrences('кот'), true)->orderBy($t->id))),
        ));
        self::assertSame([['n' => 3]], array_map(
            static fn (array $r): array => ['n' => (int) $r['n']],
            $this->db()->fetchAll(Sql::select("SELECT occurrences(body, 'кот') AS n FROM {$t} WHERE id = 8")),
        ));

        $ranked = new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($body->search('кот'))->orderBy($body->searchRank('кот'), true)->orderBy($t->id));

        if ($this->driver === 'mysql') {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage("rank() is PostgreSQL's ts_rank");
        }

        self::assertSame([8, 9, 1, 2, 5, 7], array_map(static fn (array $r): int => (int) $r['id'], $this->db()->fetchAll($ranked)));
    }

    #[TestDox('several columns as one document: words in any of them, a phrase inside one, NULL as none; the index of them, read back; the same in a transaction')]
    public function testColumns(): void
    {
        $t = new Table('s_posts', columns: ['id' => Column::integer()->primaryKey(), 'title' => Column::text()->nullable(), 'body' => Column::text()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new CreateIndex('s_posts_text', $t, [$t->title, $t->body], fulltext: true));
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'title' => 'Серый', 'body' => 'кот спит'],
            ['id' => 2, 'title' => null, 'body' => 'серый кот'],
            ['id' => 3, 'title' => 'собака', 'body' => null],
            ['id' => 4, 'title' => null, 'body' => null],
            ['id' => 5, 'title' => 'кот', 'body' => 'кот и мышь'],
        )));
        $texts = [$t->getString('title'), $t->getString('body')];
        $found = fn (string $search): array => array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where(Sql::search($texts, $search))->orderBy($t->id))),
        );
        $expected = ['серый кот' => [1, 2], '"серый кот"' => [2], '-мышь' => [1, 2, 3], 'собака or мышь' => [3, 5]];

        foreach ([false, true] as $transaction) {
            if ($transaction) {
                $this->db()->begin();
            }

            self::assertSame($expected, array_combine(array_keys($expected), array_map($found, array_keys($expected))), $transaction ? 'in a transaction' : '');

            if ($transaction) {
                $this->db()->rollBack();
            }
        }

        self::assertSame([[1, 1], [2, 1], [3, 0], [4, 0], [5, 2]], array_map(
            static fn (array $r): array => [(int) $r['id'], (int) $r['n']],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id, 'n' => Sql::occurrences($texts, 'кот')], (new Rows())->from($t)->orderBy($t->id))),
        ));
        self::assertSame([['id' => 2]], array_map(
            static fn (array $r): array => ['id' => (int) $r['id']],
            $this->db()->fetchAll(Sql::select("SELECT id FROM {$t} WHERE to_tsvector('simple', title, body) @@ websearch_to_tsquery('simple', '\"серый кот\"')")),
        ));

        $index = $this->db()->schema()->indexes('s_posts')[0] ?? null;
        self::assertInstanceOf(CreateIndex::class, $index);
        self::assertTrue($index->fulltext);
        self::assertSame($this->db()->compile(new CreateIndex('s_posts_text', $t, [$t->title, $t->body], fulltext: true))->sql, $this->db()->compile($index)->sql);
    }

    #[TestDox('a tsvector column (PostgreSQL): generated of columns, its GIN index, search and rank in its language, its words in PHP, read back; E15 in MySQL')]
    public function testTextVector(): void
    {
        $t = new Table('s_vec', columns: [
            'id' => Column::integer()->primaryKey(),
            'title' => Column::text()->nullable(),
            'body' => Column::text()->nullable(),
            'doc' => Column::textVector('russian', ['title', 'body'])->nullable(),
        ]);
        $this->db()->execute(new DropTable([$t], ifExists: true));

        if ($this->driver === 'mysql') {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('MySQL has no tsvector');
        }

        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new CreateIndex('s_vec_doc', $t, [$t->doc], fulltext: true));
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'title' => 'Серые коты', 'body' => 'спят'],
            ['id' => 2, 'title' => null, 'body' => 'серый кот и собака'],
            ['id' => 3, 'title' => 'мышь', 'body' => null],
        )));
        $doc = $t->doc;
        $ids = fn (string $search): array => array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($doc->search($search, 'russian'))->orderBy($t->id))),
        );

        self::assertSame([1, 2], $ids('серый кот'));
        self::assertSame([1, 2], $ids('"серого кота"'));
        self::assertSame([], $ids('"коты спят"')); // a phrase stays inside one column
        self::assertSame([3], $ids('-кот'));

        $row = $this->db()->fetchOne(new SelectQuery(['doc' => $doc, 'rank' => $doc->searchRank('кот', 'russian')], (new Rows())->from($t)->where($t->id->equals(2))));
        self::assertInstanceOf(\EugeneErg\Preparer\TextVector::class, $row['doc'] ?? null);
        self::assertSame(['кот' => [3], 'сер' => [2], 'собак' => [5]], $row['doc']->words);
        self::assertGreaterThan(0, $row['rank']);

        try {
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($doc->search('кот'))));
            self::fail('a search in another language');
        } catch (\LogicException $e) {
            self::assertStringContainsString("made in 'russian'", $e->getMessage());
        }

        $read = $this->db()->schema()->table('s_vec')?->getColumns()['doc'] ?? null;
        self::assertSame(['russian', ['title', 'body']], [$read?->type->language, $read?->type->sources]);
        $index = $this->db()->schema()->indexes('s_vec')[0] ?? null;
        self::assertInstanceOf(CreateIndex::class, $index);
        self::assertSame('russian', $index->fulltext);
        self::assertSame($this->db()->compile(new CreateTable($t))->sql, $this->db()->compile(new CreateTable($this->db()->schema()->table('s_vec') ?? $t))->sql);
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
