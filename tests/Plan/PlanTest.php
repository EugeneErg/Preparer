<?php

declare(strict_types=1);

namespace Tests\Plan;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Ddl\CreateFunction;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Plan\Answer;
use EugeneErg\Preparer\Plan\Transaction;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\NumericType;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Plans gone through without a database: what is sent, and in what order (docs/plan.md). */
final class PlanTest extends TestCase
{
    /** @var list<string> */
    private array $sent = [];

    #[TestDox('One query is a plan of one step')]
    public function testOne(): void
    {
        $users = $this->users();
        $plan = (new PostgresCompiler())->plan(Sql::select("SELECT u.id FROM {$users} u WHERE u.id = :id"));
        $result = $plan->run($this->answers([['id' => '7']]), ['id' => 7]);

        self::assertSame(Transaction::Any, $plan->transaction);
        self::assertSame([['id' => 7]], $result->rows());
        self::assertCount(1, $this->sent);
    }

    #[TestDox('The next query is made of the answer to the last: RETURNING in MySQL')]
    public function testDependent(): void
    {
        $users = $this->users();
        $plan = (new MySqlCompiler())->plan(Sql::statement("UPDATE {$users} u SET age = 1 WHERE u.age > 5 RETURNING u.id"));
        $rows = $plan->run($this->answers([['__k0' => 3], ['__k0' => 4]], [], [['id' => 3], ['id' => 4]]))->rows();

        self::assertSame(Transaction::Atomic, $plan->transaction);
        self::assertSame([['id' => 3], ['id' => 4]], $rows);
        self::assertStringContainsString('FOR UPDATE', $this->sent[0]);
        self::assertStringStartsWith('UPDATE', $this->sent[1]);
        self::assertStringContainsString('IN (?, ?)', $this->sent[1]);
        self::assertStringStartsWith('SELECT', $this->sent[2]);
    }

    #[TestDox('A plan may be run again: a transaction that lost to another is')]
    public function testAgain(): void
    {
        $users = $this->users();
        $plan = (new MySqlCompiler())->plan(Sql::statement("DELETE FROM {$users} u WHERE u.age > 5 RETURNING u.id"));
        $plan->run($this->answers([['id' => 3, '__k0' => 3]], []));
        $first = $this->sent;
        $this->sent = [];
        $plan->run($this->answers([['id' => 3, '__k0' => 3]], []));

        self::assertSame($first, $this->sent);
    }

    #[TestDox('A function of MySQL is tried under another name before the old one is dropped')]
    public function testReplacedFunction(): void
    {
        $plan = (new MySqlCompiler())->plan($this->replacing());
        $plan->run($this->answers([], [], [], []));

        self::assertSame(Transaction::Outside, $plan->transaction);
        self::assertSame(['DROP FUNCTION IF EXISTS `f_preparer`', 'CREATE FUNCTION `f_preparer`', 'DROP FUNCTION IF EXISTS `f_preparer`'], array_map(static fn (string $s): string => explode(' (', $s)[0], array_slice(array_map(static fn (string $s): string => str_replace('`(', '` (', $s), $this->sent), 0, 3)));
        self::assertStringStartsWith("DROP FUNCTION IF EXISTS `f`;\nCREATE FUNCTION `f`", $this->sent[3]); // sent as one
        self::assertCount(4, $this->sent);
    }

    #[TestDox('With a mistake in the new function nothing is done to the old one')]
    public function testMistakenFunction(): void
    {
        $this->assertFails((new MySqlCompiler())->plan($this->replacing()), $this->answers([], new \RuntimeException('syntax')), 'syntax');
        self::assertCount(2, $this->sent);
    }

    #[TestDox('What was set for a statement is put back though it fails; the first failure is told')]
    public function testPutBack(): void
    {
        $users = $this->users();
        $index = new CreateIndex('i', $users, [$users->getString('name')], fulltext: true);
        $this->assertFails((new MySqlCompiler())->plan($index), $this->answers([], [], new \RuntimeException('first'), new \RuntimeException('second')), 'first');
        self::assertSame('SET SESSION innodb_ft_enable_stopword = @preparer_stopwords', $this->sent[3]);
    }

    #[TestDox('The broken index of CREATE INDEX CONCURRENTLY: before and after')]
    public function testBrokenIndex(): void
    {
        $users = $this->users();
        $plan = (new PostgresCompiler())->plan(new CreateIndex('i', $users, [$users->getNumeric('age')], concurrently: true));
        $this->assertFails($plan, $this->answers([], new QueryException(new CompiledQuery('x'), 'twice', '23505'), [['schema' => 'public']], []), 'twice');
        self::assertSame(Transaction::Outside, $plan->transaction);
        self::assertSame('DROP INDEX CONCURRENTLY IF EXISTS "public"."i"', $this->sent[3]);
        self::assertStringContainsString('i.relname = $1 AND t.relname = $2', $this->sent[0]);

        // the name is of one that serves
        $this->sent = [];
        $this->assertFails($plan, $this->answers([], new QueryException(new CompiledQuery('x'), 'exists', '42P07')), 'exists');
        self::assertCount(2, $this->sent);
    }

    #[TestDox('CALL: one query in PostgreSQL and one more for what is written there otherwise, three in MySQL, in a transaction')]
    public function testCalled(): void
    {
        $call = (new DbProcedure('p', ['n' => Column::integer(), 'm' => Column::integer()], ['m' => Column::integer(), 'long' => Column::duration()]))(1, 2);
        $plan = (new PostgresCompiler())->plan($call);
        self::assertSame(Transaction::Any, $plan->transaction);
        self::assertSame(['m' => 4], array_diff_key($plan->run($this->answers([['m' => 4, 'long' => '00:01:00']], [['long' => 60000000]]))->rows()[0], ['long' => 1]));
        self::assertSame('CALL "p"(CAST($1 AS integer), CAST($2 AS integer), NULL)', $this->sent[0]);
        self::assertStringContainsString('CAST($1 AS interval', $this->sent[1]);

        $this->sent = [];
        $plan = (new MySqlCompiler())->plan($call);
        self::assertSame(Transaction::Atomic, $plan->transaction);
        $plan->run($this->answers([], [], [['m' => 4, 'long' => null]]));
        self::assertSame(['SET @`preparer_m` = ?', 'CALL `p`(?, @`preparer_m`, @`preparer_long`)', 'SELECT @`preparer_m` AS `m`, @`preparer_long` AS `long`'], $this->sent);
    }

    #[TestDox('A plan left halfway does nothing more')]
    public function testLeft(): void
    {
        $steps = (new MySqlCompiler())->plan($this->replacing())->start();
        $steps->current();
        unset($steps);
        $users = $this->users();
        $steps = (new MySqlCompiler())->plan(new CreateIndex('i', $users, [$users->getString('name')], fulltext: true))->start();
        $steps->current();
        $steps->send($this->answer([]));
        unset($steps);
        self::assertSame([], $this->sent);
    }

    #[TestDox('The package knows no driver')]
    public function testNoPdo(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src', \FilesystemIterator::SKIP_DOTS));
        $found = [];

        foreach ($files as $file) {
            assert($file instanceof \SplFileInfo);
            $path = $file->getPathname();

            if (preg_match('/^use PDO|\\\\PDO|\bPDO::|\bPDO(Statement|Exception)? \$|Preparer\\\\Database\\\\/m', (string) file_get_contents($path)) === 1) {
                $found[] = $path;
            }
        }

        self::assertSame([], $found);
    }

    private function users(): Table
    {
        return new Table('users', columns: ['id' => Column::integer()->primaryKey(), 'name' => Column::text(), 'age' => Column::integer()]);
    }

    private function replacing(): Statement
    {
        return new CreateFunction(new DbFunction('f', ['n' => Column::integer()], Column::integer(), static fn ($a): NumericType => $a->n->plus(1)), orReplace: true);
    }

    /**
     * @param list<array<string, mixed>>|\Throwable ...$answers
     *
     * @return \Closure(CompiledQuery): Answer
     */
    private function answers(array|\Throwable ...$answers): \Closure
    {
        return function (CompiledQuery $query) use (&$answers): Answer {
            $this->sent[] = $query->sql;
            $answer = array_shift($answers) ?? throw new \LogicException('Not expected: ' . $query->sql);

            return $answer instanceof \Throwable ? throw $answer : $this->answer($answer);
        };
    }

    /** @param list<array<string, mixed>> $rows */
    private function answer(array $rows): Answer
    {
        return new class ($rows) implements Answer {
            /** @param list<array<string, mixed>> $rows */
            public function __construct(private readonly array $rows)
            {
            }

            public function rows(): array
            {
                return $this->rows;
            }

            public function count(): int
            {
                return count($this->rows);
            }

            public function lastId(): int
            {
                return 0;
            }

            public function columns(): array
            {
                return [];
            }
        };
    }

    /** @param \Closure(CompiledQuery): Answer $send */
    private function assertFails(\EugeneErg\Preparer\Plan\Plan $plan, \Closure $send, string $message): void
    {
        try {
            $plan->run($send);
        } catch (\Throwable $e) {
            self::assertStringContainsString($message, $e->getMessage());

            return;
        }

        self::fail('It has not failed.');
    }
}
