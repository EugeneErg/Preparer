<?php

declare(strict_types=1);

namespace Tests\Syntax;

use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\TextSearch;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Full-text search (docs/search.md): how the search is read, the SQL of both dialects, what is refused. */
final class SearchSyntaxTest extends TestCase
{
    #[TestDox('The search is read as a search box: words, "phrases", -not, or; a word with punctuation is a phrase of its parts')]
    public function testParse(): void
    {
        $terms = static fn (string $s): array => array_map(
            static fn (array $branch): array => array_map(static fn (array $t): string => ($t['negated'] ? '-' : '') . implode(' ', $t['words']), $branch),
            TextSearch::parse($s)->branches,
        );

        self::assertSame([['серый', 'кот', '-собака']], $terms('серый  кот -собака'));
        self::assertSame([['серый кот'], ['мышь']], $terms('"серый кот" OR мышь'));
        self::assertSame([['кот баюн', 'bob example com']], $terms('кот-баюн bob@example.com'));
        self::assertSame([['-серый кот'], ['or']], $terms('or -"серый кот" or "or" or'));
        self::assertSame([['незакрытая фраза']], $terms('"незакрытая фраза'));
        self::assertTrue(TextSearch::parse(' -- "" ! ')->isEmpty());
    }

    #[TestDox('Objects and the string give the same SQL: PostgreSQL to_tsvector @@ phraseto_tsquery, MySQL MATCH … AGAINST in boolean mode')]
    public function testSql(): void
    {
        $t = new Table('docs');
        $objects = new SelectQuery(['id' => $t->getNumeric('id')], (new Rows())->from($t)->where($t->getString('body')->search('серый кот -"чёрный кот" or мышь')));
        $string = Sql::select("SELECT id FROM {$t} WHERE to_tsvector('simple', body) @@ websearch_to_tsquery('simple', 'серый кот -\"чёрный кот\" or мышь')");

        foreach ([new PostgresCompiler(), new MySqlCompiler()] as $compiler) {
            self::assertSame($compiler->compile($objects)->sql, $compiler->compile($string)->sql);
        }

        $mysql = (new MySqlCompiler())->compile($objects);
        self::assertStringContainsString('WHERE (MATCH (`t1`.`body`) AGAINST (? IN BOOLEAN MODE) > 0)', $mysql->sql);
        self::assertSame(['(+"серый" +"кот" -"чёрный кот") (+"мышь")'], $mysql->params);

        self::assertFalse($mysql->searchSeesUncommitted);

        // in a transaction: the text itself, the index would not see the transaction's own rows
        $open = (new MySqlCompiler())->inTransaction()->compile($objects);
        self::assertStringContainsString("REGEXP_LIKE(`t1`.`body`, ?, 'i')", $open->sql);
        self::assertTrue($open->searchSeesUncommitted);
        self::assertSame('(?<![\\p{L}\\p{N}_])чёрный[^\\p{L}\\p{N}_]+кот(?![\\p{L}\\p{N}_])', $open->params[2]);

        $pg = (new PostgresCompiler())->compile($objects);
        self::assertStringContainsString("to_tsvector('simple', \"t1\".\"body\") @@ ", $pg->sql);
        self::assertSame(['серый', 'кот', 'чёрный кот', 'мышь'], $pg->params);
        self::assertTrue($pg->searchSeesUncommitted);
        self::assertNull((new PostgresCompiler())->compile(new SelectQuery(['id' => $t->getNumeric('id')], (new Rows())->from($t)))->searchSeesUncommitted);
    }

    #[TestDox('In a language: the configuration written into the SQL (an index on it serves), the same from the string; E15 in MySQL')]
    public function testLanguage(): void
    {
        $t = new Table('docs');
        $objects = new SelectQuery(['id' => $t->getNumeric('id')], (new Rows())->from($t)->where($t->getString('body')->search('коты', 'russian')));
        $string = Sql::select("SELECT id FROM {$t} WHERE to_tsvector('russian', body) @@ websearch_to_tsquery('russian', 'коты')");
        $pg = (new PostgresCompiler())->compile($objects);

        self::assertStringContainsString("to_tsvector('russian', \"t1\".\"body\") @@ (phraseto_tsquery('russian', CAST(", $pg->sql);
        self::assertSame($pg->sql, (new PostgresCompiler())->compile($string)->sql);

        try {
            (new MySqlCompiler())->compile($objects);
            self::fail('MySQL has no languages');
        } catch (PlacementException $e) {
            self::assertStringContainsString("PostgreSQL's alone", $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $t->getString('body')->search('коты', "russian'); DROP TABLE docs; --");
    }

    #[TestDox('occurrences(text, \'…\') and ts_rank(to_tsvector(…), websearch_to_tsquery(…)) from the string are the objects\' SQL')]
    public function testScores(): void
    {
        $t = new Table('docs');
        $body = $t->getString('body');
        $objects = new SelectQuery(['n' => $body->occurrences('кот'), 'r' => $body->searchRank('коты', 'russian')], (new Rows())->from($t));
        $string = Sql::select("SELECT occurrences(body, 'кот') AS n, ts_rank(to_tsvector('russian', body), websearch_to_tsquery('russian', 'коты')) AS r FROM {$t}");
        $pg = (new PostgresCompiler())->compile($objects);

        self::assertSame($pg->sql, (new PostgresCompiler())->compile($string)->sql);
        self::assertStringContainsString("COALESCE(regexp_count(\"t1\".\"body\", ", $pg->sql);
        self::assertStringContainsString("COALESCE(ts_rank(to_tsvector('russian', \"t1\".\"body\"), (phraseto_tsquery('russian', ", $pg->sql);
        self::assertStringContainsString('FROM regexp_matches(', (new PostgresCompiler(false, '14'))->compile($objects)->sql);

        $mysql = (new MySqlCompiler())->compile(new SelectQuery(['n' => $body->occurrences('кот')], (new Rows())->from($t)));
        self::assertStringContainsString("REGEXP_REPLACE(`t1`.`body`, ?, _utf8mb4 X'EE8080', 1, 0, 'i')", $mysql->sql);

        $this->expectException(PlacementException::class);
        (new MySqlCompiler())->compile(new SelectQuery(['r' => $body->searchRank('кот')], (new Rows())->from($t)));
    }

    #[TestDox('A tsvector column: generated of its columns in PostgreSQL, the same document as Sql::search(); tsvector in the string; E15 in MySQL')]
    public function testTextVector(): void
    {
        $t = new \EugeneErg\Preparer\Source\Table('posts', columns: [
            'title' => \EugeneErg\Preparer\Schema\Column::text(),
            'doc' => \EugeneErg\Preparer\Schema\Column::textVector('russian', ['title', 'body']),
            'other' => \EugeneErg\Preparer\Schema\Column::textVector(null)->nullable(),
        ]);
        $sql = (new PostgresCompiler())->compile(new \EugeneErg\Preparer\Ddl\CreateTable($t))->sql;

        self::assertStringContainsString("\"doc\" tsvector GENERATED ALWAYS AS (ts_delete(to_tsvector('russian', COALESCE(\"title\", '')) || '''|'':1'::tsvector || to_tsvector('russian', COALESCE(\"body\", '')), '|')) STORED NOT NULL", $sql);
        self::assertStringContainsString('"other" tsvector)', $sql);
        $read = Sql::statement('CREATE TABLE v (doc tsvector NULL)');
        self::assertInstanceOf(\EugeneErg\Preparer\Ddl\CreateTable::class, $read);
        self::assertSame(\EugeneErg\Preparer\Schema\TypeKind::TextVector, $read->table->getColumns()['doc']->type->kind);

        $this->expectException(PlacementException::class);
        (new MySqlCompiler())->compile(new \EugeneErg\Preparer\Ddl\CreateTable($t));
    }

    #[TestDox('Refused: no \'simple\', @@ of anything else, a word too short for the MySQL index, a search of an expression in MySQL')]
    public function testRefused(): void
    {
        $t = new Table('docs');

        foreach ([
            static fn (): SelectQuery => Sql::select("SELECT id FROM {$t} WHERE to_tsvector(body) @@ websearch_to_tsquery('simple', 'кот')"),
            static fn (): SelectQuery => Sql::select("SELECT id FROM {$t} WHERE to_tsvector('english', body) @@ websearch_to_tsquery('simple', 'кот')"),
            static fn (): SelectQuery => Sql::select("SELECT id FROM {$t} WHERE to_tsvector('simple', body) @@ websearch_to_tsquery('кот')"),
            static fn (): SelectQuery => Sql::select("SELECT id FROM {$t} WHERE body @@ websearch_to_tsquery('simple', 'кот')"),
            static fn (): SelectQuery => Sql::select("SELECT id FROM {$t} WHERE to_tsvector('simple', body) @@ websearch_to_tsquery('simple', :q)"),
        ] as $i => $build) {
            try {
                $build();
                self::fail('refused #' . $i);
            } catch (SyntaxException) {
                self::addToAssertionCount(1);
            }
        }

        $short = new SelectQuery(['id' => $t->getNumeric('id')], (new Rows())->from($t)->where($t->getString('body')->search('кот и пёс')));
        self::assertStringContainsString('AGAINST', (new MySqlCompiler('8.0.19', [1, 84]))->compile($short)->sql);

        try {
            (new MySqlCompiler())->compile($short);
            self::fail('a short word');
        } catch (PlacementException $e) {
            self::assertStringContainsString('"и" would never be found', $e->getMessage());
        }

        $this->expectException(PlacementException::class);
        (new MySqlCompiler())->compile(new SelectQuery(['id' => $t->getNumeric('id')], (new Rows())->from($t)->where($t->getString('body')->lower()->search('кот'))));
    }
}
