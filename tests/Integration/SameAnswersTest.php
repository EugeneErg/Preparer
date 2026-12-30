<?php

declare(strict_types=1);

namespace Tests\Integration;

use Closure;
use DateTimeInterface;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Connection;
use Throwable;

/**
 * Queries made at random, the same ones every time: both databases have to give the same rows. What is found so is written
 * by no one on purpose: a constant alone in a function, a CASE inside COUNT, an OR in ORDER BY.
 *
 * Texts are not put in order here: which of "Ann" and "ab" is first says the language of the database.
 */
final class SameAnswersTest extends TestCase
{
    private const QUERIES = 250;

    private const ATOMS = [
        'int' => ['t.i', 't.j', '3', '0', '10', '-2'],
        'dec' => ['t.d', 't.e', '1.5', '0.25', '10.00'],
        'text' => ['t.s', 't.r', "'ab'", "''", "'Ann'"],
        'bool' => ['t.b', 't.c', 'TRUE', 'FALSE'],
        'date' => ['t.t', 't.u', "TIMESTAMP '2026-01-31 08:09:10'"],
        'day' => ['t.y', "DATE '2026-02-28'"],
    ];

    private Randomizer $random;

    /** @var list<Connection> */
    private array $databases = [];

    /** @return iterable<array{int}> */
    public static function seeds(): iterable
    {
        $sets = getenv('RANDOM_SETS'); // more than there is time for every day: RANDOM_SETS=100

        for ($seed = 1; $seed <= (int) ($sets === false ? 4 : $sets); $seed++) {
            yield [$seed];
        }
    }

    #[DataProvider('seeds')]
    #[TestDox('Random queries, set $seed')]
    public function testRandom(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));

        for ($n = 0; $n < self::QUERIES; $n++) {
            $sql = $this->query();
            $answers = $this->answers($sql);

            self::assertIsArray($answers[0], "$sql\n" . (is_string($answers[0]) ? $answers[0] : ''));
            self::assertSame($answers[0], $answers[1], $sql);
        }
    }

    /** @return iterable<string, array{string, list<mixed>}> */
    public static function found(): iterable
    {
        $row = static fn (string $value): string => "SELECT $value AS x FROM {t} t ORDER BY t.id";
        $all = static fn (string $value): string => "SELECT $value AS x FROM {t} t";
        $by = static fn (string $order): string => "SELECT t.id AS x FROM {t} t ORDER BY $order, t.id";

        yield 'NOT beside IS NULL' => [$row('(NOT t.b) IS NULL'), [false, true, false]];
        yield 'NOT beside =' => [$row('t.c = (NOT t.b)'), [true, null, true]];
        yield 'a sum of constants' => [$all('SUM(10)'), [30.0]];
        yield 'a count of constants' => [$all('COUNT(3)'), [3.0]];
        yield 'constants of a condition' => [$all('SUM(CASE WHEN t.c THEN 1 ELSE 0 END)'), [2.0]];
        yield 'a constant in a list with columns' => [$row('3 IN (10, t.id)'), [false, false, true]];
        yield 'a constant between columns' => [$row('2 BETWEEN t.id AND 10'), [true, true, false]];
        yield 'a constant is NULL' => [$row("'ab' IS NULL"), [false, false, false]];
        yield 'the least boolean' => [$all('MIN(t.c)'), [false]];
        yield 'the greatest boolean' => [$all('MAX(t.b)'), [true]];
        yield 'LIKE of a constant' => [$row("'Ann' LIKE '%a%'"), [false, false, false]];
        yield 'POSITION in a constant' => [$row("POSITION('A' IN 'ab')"), [0.0, 0.0, 0.0]];
        yield 'rounding a constant' => [$row('ROUND(0.25, 1)'), [0.3, 0.3, 0.3]];
        yield 'part of a second after NULLIF' => [$row("NULLIF(t.t, t.u) - INTERVAL '1' DAY"), ['2026-01-30 10:20:30.000000', null, '2026-02-28 00:00:00.500000']];
        yield 'the greatest of numbers of unlike digits' => [$row('GREATEST(CAST(3 AS numeric), 10.00)'), [10.0, 10.0, 10.0]];
        yield 'ordered by OR with NULL' => [$by('t.b OR t.b'), [3.0, 1.0, 2.0]];
        yield 'ordered by a constant' => [$by('FALSE'), [1.0, 2.0, 3.0]];
        yield 'a name of the list IS NULL' => ['SELECT t.b AS x FROM {t} t ORDER BY x IS NULL DESC, t.id', [null, true, false]];
    }

    /** @param list<mixed> $expected */
    #[DataProvider('found')]
    #[TestDox('Found at random: $_dataName')]
    public function testFound(string $sql, array $expected): void
    {
        foreach ($this->answers($sql) as $answer) {
            self::assertIsArray($answer, is_string($answer) ? $answer : '');
            self::assertSame($expected, array_column($answer, 'x'));
        }
    }

    protected function setUp(): void
    {
        $table = self::table();
        $this->databases = array_map(static function (string $dsn) use ($table): Connection {
            $of = getenv($dsn);
            $db = new Connection(new PDO($of !== false && $of !== '' ? $of : self::markTestSkipped("No database configured: $dsn.")));
            $db->execute(new DropTable([$table], ifExists: true));
            $db->execute(new CreateTable($table));
            $db->execute(new InsertQuery($table, new Values(
                ['id' => 1, 'i' => 5, 'j' => 2, 'd' => '12.50', 'e' => '0.125', 's' => 'Ann', 'r' => 'xay', 'b' => true, 'c' => false, 't' => '2026-01-31 10:20:30', 'u' => '2025-12-31 23:59:59', 'y' => '2026-02-28'],
                ['id' => 2, 'i' => null, 'j' => -3, 'd' => null, 'e' => '-7.500', 's' => null, 'r' => '', 'b' => null, 'c' => true, 't' => null, 'u' => '2024-02-29 00:00:00', 'y' => '2024-02-29'],
                ['id' => 3, 'i' => -7, 'j' => 10, 'd' => '-0.01', 'e' => '100.000', 's' => 'яблоко', 'r' => ' a b ', 'b' => false, 'c' => true, 't' => '2026-03-01 00:00:00.5', 'u' => '2026-06-15 12:00:00', 'y' => '2026-12-31'],
            )));

            return $db;
        }, ['PREPARER_PG_DSN', 'PREPARER_MYSQL_DSN']);

    }

    protected function tearDown(): void
    {
        foreach ($this->databases as $db) {
            $db->execute(new DropTable([self::table()], ifExists: true));
        }
    }

    /** @return list<mixed> the rows of each database, or what it said of the query */
    private function answers(string $sql): array
    {
        return array_map(static function (Connection $db) use ($sql): mixed {
            try {
                return self::plain($db->fetchAll(Sql::statement(str_replace('{t}', (string) self::table(), $sql)))); // @phpstan-ignore preparer.sqlNotLiteral (made by the test)
            } catch (Throwable $e) {
                return $e->getMessage();
            }
        }, $this->databases);
    }

    /** @return Table<*> */
    private static function table(): Table
    {
        return new Table('same_answers', columns: [
            'id' => Column::integer()->primaryKey(), 'i' => Column::integer()->nullable(), 'j' => Column::integer(), 'd' => Column::decimal(10, 2)->nullable(), 'e' => Column::decimal(8, 3),
            's' => Column::varchar(20)->nullable(), 'r' => Column::text(), 'b' => Column::boolean()->nullable(), 'c' => Column::boolean(), 't' => Column::timestamp()->nullable(), 'u' => Column::timestamp(), 'y' => Column::date(),
        ]);
    }

    private function query(): string
    {
        $type = $this->one(array_keys(self::ATOMS));

        do {
            $value = $this->value($type, $this->random->getInt(1, 3));
        } while (is_numeric($value)); // GROUP BY 3 is of a column

        $condition = $this->value('bool', 2);
        $of = $type === 'text' ? 'COUNT' : $this->one(['MIN', 'MAX', 'COUNT']); // the least text is of the language too

        return match ($this->random->getInt($type === 'text' ? 0 : 2, 6)) {
            0, 6 => "SELECT $value AS x FROM {t} t ORDER BY t.id",
            1, 2 => "SELECT COUNT($value) AS x, COUNT(*) FILTER (WHERE $condition) AS n FROM {t} t",
            3 => "SELECT $of($value) AS x" . (in_array($type, ['int', 'dec'], true) ? ", SUM($value) AS y" : '') . " FROM {t} t WHERE $condition",
            4 => "SELECT t.id AS x FROM {t} t WHERE $condition ORDER BY " . ($type === 'text' ? '' : "$value, ") . 't.id',
            default => "SELECT t.id AS x, $of($value) OVER (PARTITION BY t.c ORDER BY t.id) AS y, LAG($value) OVER (ORDER BY t.id) AS z FROM {t} t ORDER BY t.id",
        };
    }

    /** A value of $type, of others at most $depth levels down. */
    private function value(string $type, int $depth): string
    {
        if ($depth === 0 || $this->random->getInt(0, 4) === 0) {
            return $this->one(self::ATOMS[$type]);
        }

        $of = fn (string $type): string => $this->value($type, $depth - 1);
        $number = $this->one(['int', 'dec']);
        $any = [
            fn (): string => "CASE WHEN {$of('bool')} THEN {$of($type)} ELSE {$of($type)} END",
            fn (): string => "COALESCE({$of($type)}, {$of($type)})",
            fn (): string => "NULLIF({$of($type)}, {$of($type)})",
        ];
        $own = $this->functions($of, $number)[$type];

        return $this->one([...$any, ...$own, ...$own])();
    }

    /**
     * @param Closure(string): string $of
     *
     * @return array<string, non-empty-list<Closure(): string>>
     */
    private function functions(Closure $of, string $number): array
    {
        return [
            'int' => [
                fn (): string => "({$of('int')} {$this->one(['+', '-', '*'])} {$of('int')})",
                static fn (): string => "MOD({$of('int')}, NULLIF(t.j, {$of('int')}))",
                static fn (): string => "CHAR_LENGTH({$of('text')})",
                static fn (): string => "ABS({$of('int')})",
                static fn (): string => "SIGN({$of($number)})",
                static fn (): string => "CAST({$of('dec')} AS integer)",
                static fn (): string => "GREATEST({$of('int')}, {$of('int')})",
                fn (): string => "EXTRACT({$this->one(['YEAR', 'MONTH', 'DAY', 'HOUR'])} FROM {$of('date')})",
                static fn (): string => "POSITION({$of('text')} IN {$of('text')})",
            ],
            'dec' => [
                fn (): string => "({$of('dec')} {$this->one(['+', '-', '*'])} {$of($number)})",
                fn (): string => "ROUND({$of('dec')}, {$this->random->getInt(0, 3)})",
                static fn (): string => "({$of($number)} / NULLIF(t.e, {$of($number)}))",
                fn (): string => "{$this->one(['ABS', 'FLOOR', 'CEIL'])}({$of('dec')})",
                static fn (): string => "LEAST({$of('dec')}, {$of('dec')})",
                static fn (): string => "CAST({$of('int')} AS numeric(12, 2))",
            ],
            'text' => [
                fn (): string => "{$this->one(['UPPER', 'LOWER', 'TRIM'])}({$of('text')})",
                static fn (): string => "({$of('text')} || {$of('text')})",
                fn (): string => "SUBSTRING({$of('text')} FROM {$this->random->getInt(1, 3)} FOR {$this->random->getInt(0, 4)})",
                static fn (): string => "CAST({$of('int')} AS text)",
                static fn (): string => "LPAD({$of('text')}, 5, '*')",
            ],
            'bool' => [
                fn (): string => "({$of($number)} {$this->one(['=', '<', '>=', '<>'])} {$of('int')})",
                fn (): string => "({$of('text')} {$this->one(['=', '<>'])} {$of('text')})",
                fn (): string => "({$of('bool')} {$this->one(['AND', 'OR'])} {$of('bool')})",
                static fn (): string => "(NOT {$of('bool')})",
                fn (): string => "({$of('bool')} {$this->one(['=', '<>'])} {$of('bool')})",
                fn (): string => "({$of($this->one(['int', 'text', 'date', 'bool']))} IS NULL)",
                static fn (): string => "({$of('int')} IN ({$of('int')}, {$of('int')}))",
                static fn (): string => "({$of('text')} LIKE '%a%')",
                fn (): string => "({$of('date')} {$this->one(['<', '>=', '='])} {$of('date')})",
                static fn (): string => "({$of('int')} BETWEEN {$of('int')} AND {$of('int')})",
            ],
            'date' => [
                fn (): string => "({$of('date')} + INTERVAL '{$this->random->getInt(1, 40)}' {$this->one(['DAY', 'HOUR'])})",
                fn (): string => "DATE_TRUNC('{$this->one(['day', 'month', 'hour'])}', {$of('date')})",
            ],
            'day' => [static fn (): string => "CAST({$of('date')} AS date)"],
        ];
    }

    /**
     * @template T
     *
     * @param non-empty-list<T> $of
     *
     * @return T
     */
    private function one(array $of): mixed
    {
        return $of[$this->random->getInt(0, count($of) - 1)];
    }

    /** Numbers by what they are: 2.50 of one database is 2.5 of another where no digits were asked for. */
    private static function plain(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_map(self::plain(...), $value),
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s.u'),
            is_int($value), is_float($value), is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value) === 1 => round((float) $value, 8) + 0.0,
            default => $value,
        };
    }
}
