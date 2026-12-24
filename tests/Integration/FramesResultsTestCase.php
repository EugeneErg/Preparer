<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Query\SelectQuery;
use DateInterval;
use Tests\Connection;
use EugeneErg\Preparer\Enum\Exclude;
use EugeneErg\Preparer\Enum\Nulls;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** The frames of windows (docs/queries.md, §3): each against the same rows counted here, one by one. */
abstract class FramesResultsTestCase extends TestCase
{
    /** [id, k, d — days of January 2026, v] */
    private const ROWS = [
        [1, 1, 1, 10], [2, 1, 1, null], [3, 2, 3, 7], [4, 4, 4, 12], [5, 4, 9, 3], [6, 4, 9, 30], [7, 5, 10, null], [8, 8, 17, 5], [9, 8, 24, 21], [10, null, null, 100], [11, null, null, 2],
    ];

    private ?PDO $pdo = null;

    abstract protected static function connect(): ?PDO;

    abstract protected static function prepare(PDO $pdo): void;

    protected function setUp(): void
    {
        $this->pdo = static::connect();

        if ($this->pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        static::prepare($this->pdo);
        $this->pdo->exec('DROP TABLE IF EXISTS f');
        $this->pdo->exec('CREATE TABLE f (id int PRIMARY KEY, k int, d date, v int)');

        foreach (self::ROWS as [$id, $k, $d, $v]) {
            $this->pdo->exec(sprintf('INSERT INTO f VALUES (%d, %s, %s, %s)', $id, $k ?? 'NULL', $d === null ? 'NULL' : sprintf("'2026-01-%02d'", $d), $v ?? 'NULL'));
        }
    }

    #[TestDox('ROWS, GROUPS and RANGE between any bounds, with any EXCLUDE: the same as counted by hand')]
    public function testEveryFrame(): void
    {
        $f = $this->table();
        $bounds = [[null, -1], [null, 0], [-2, -1], [-1, 0], [-1, 1], [0, 0], [0, 2], [1, 3], [0, null], [2, null], [null, null], [-3, 2]];
        $checked = 0;

        foreach (['ROWS', 'GROUPS', 'RANGE', 'DAYS'] as $kind) {
            foreach ($bounds as [$start, $end]) {
                foreach ([null, ...Exclude::cases()] as $exclude) {
                    $q = (new Rows())->from($f);
                    $w = $q->window()->orderBy($kind === 'DAYS' ? $f->getDateTime('d') : $f->getInteger('k'));
                    $w = $kind === 'ROWS' ? $w->orderBy($f->getInteger('id')) : $w;
                    $days = static function (?int $n): DateInterval|int|null {
                        $interval = new DateInterval('P' . abs($n ?? 0) . 'D');
                        $interval->invert = $n < 0 ? 1 : 0;

                        return $n === null || $n === 0 ? $n : $interval;
                    };
                    $w = match ($kind) {
                        'ROWS' => $w->rows($start, $end, $exclude),
                        'GROUPS' => $w->groups($start, $end, $exclude),
                        'RANGE' => $w->range($start, $end, $exclude),
                        'DAYS' => $w->range($days($start), $days($end), $exclude),
                    };
                    $v = $f->getInteger('v');
                    $q = new SelectQuery(['id' => $f->getInteger('id'), 'n' => $w->count(), 'c' => $w->count($v), 's' => $w->sum($v), 'a' => $w->avg($v), 'lo' => $w->min($v), 'hi' => $w->max($v), 'big' => $w->sum($v, $v->greater(9))], $q->orderBy($f->getInteger('id')));

                    try {
                        $rows = $this->db()->fetchAll($q);
                    } catch (PlacementException $e) {
                        // MySQL: said, not given otherwise
                        self::assertStringContainsString('EXCLUDE', $e->getMessage());
                        self::assertInstanceOf(MySqlFramesTest::class, $this);
                        continue;
                    }

                    $number = static fn (mixed $x): ?float => $x === null ? null : round((float) $x, 3);
                    self::assertSame(
                        self::byHand($kind, $start, $end, $exclude),
                        array_map(static fn (array $row): array => array_map($number, array_values($row)), $rows),
                        "$kind " . var_export($start, true) . ' ' . var_export($end, true) . ' ' . ($exclude->value ?? ''),
                    );
                    ++$checked;
                }
            }
        }

        self::assertGreaterThan(150, $checked);
    }

    #[TestDox('IGNORE NULLS of LAG, LEAD and of the values of a frame: as if the rows without the value were not there')]
    public function testIgnoreNulls(): void
    {
        $f = $this->table();
        [$id, $v] = [$f->getInteger('id'), $f->getInteger('v')];
        $values = array_column(self::ROWS, 3);
        $known = static fn (int $from, int $to): array => array_values(array_filter(array_slice($values, max($from, 0), max($to + 1 - max($from, 0), 0)), static fn (?int $x): bool => $x !== null));

        foreach (['ROWS', 'GROUPS', 'RANGE'] as $kind) {
            foreach ([[null, 0], [null, -1], [-2, 2], [-1, 1], [0, null], [1, 3], [null, null]] as [$start, $end]) {
                $q = (new Rows())->from($f);
                $w = $q->window()->orderBy($id);
                $w = match ($kind) {
                    'ROWS' => $w->rows($start, $end),
                    'GROUPS' => $w->groups($start, $end),
                    'RANGE' => $w->range($start, $end),
                };
                $q = new SelectQuery([
                    'id' => $id,
                    'first' => $w->firstValue($v, ignoreNulls: true),
                    'last' => $w->lastValue($v, ignoreNulls: true),
                    'second' => $w->nthValue($v, 2, ignoreNulls: true),
                    'before' => $w->lag($v, ignoreNulls: true),
                    'after' => $w->lead($v, 2, -1, ignoreNulls: true),
                ], $q->orderBy($id));
                $expected = [];

                foreach (array_keys($values) as $i) {
                    $in = $known($start === null ? 0 : $i + $start, $end === null ? count($values) : $i + $end);
                    $before = $known(0, $i - 1);
                    $expected[] = [$i + 1, $in[0] ?? null, $in[count($in) - 1] ?? null, $in[1] ?? null, $before[count($before) - 1] ?? null, $known($i + 1, count($values))[1] ?? -1];
                }

                self::assertEquals($expected, array_map('array_values', $this->db()->fetchAll($q)), "$kind " . var_export($start, true) . ' ' . var_export($end, true));
            }
        }

        // equal by the order: the last of them all, whichever row it is
        self::assertEquals([[1, 10], [2, 10], [3, 7], [7, 30]], array_map('array_values', $this->db()->fetchAll(Sql::select(
            'SELECT x.id, x.last_value(x.v) IGNORE NULLS OVER (ORDER BY x.k, x.v) n FROM (FROM f) x WHERE x.id IN (1, 2, 3, 7) ORDER BY x.id',
        ))));
        // of groups, by an expression they are grouped by
        self::assertEquals([[1, null], [2, 1], [4, 2]], array_map('array_values', $this->db()->fetchAll(Sql::select(
            'SELECT ABS(k) a, LAG(ABS(k)) IGNORE NULLS OVER (ORDER BY ABS(k)) b FROM f WHERE k < 5 GROUP BY ABS(k) ORDER BY a',
        ))));
    }

    #[TestDox('First and last values of a frame without its row; NULLs first; a fraction; a window beside groups')]
    public function testOthers(): void
    {
        $f = $this->table();
        $q = (new Rows())->from($f)->where($f->getInteger('id')->lessOrEquals(4));
        $w = $q->window()->orderBy($f->getInteger('id'))->rows(-1, 1, Exclude::CurrentRow);
        $q = new SelectQuery(['id' => $f->getInteger('id'), 'a' => $w->firstValue($f->getInteger('id')), 'b' => $w->lastValue($f->getInteger('id'))], $q->orderBy($f->getInteger('id')));
        self::assertEquals([[1, 2, 2], [2, 1, 3], [3, 2, 4], [4, 3, 3]], array_map('array_values', $this->db()->fetchAll($q)));

        $q = (new Rows())->from($f);
        $w = $q->window()->orderBy($f->getInteger('k'), nulls: Nulls::First)->range(null, -1);
        self::assertEquals([[1, 2], [5, 5], [10, 2]], array_map('array_values', array_values(array_filter(
            $this->db()->fetchAll(new SelectQuery(['id' => $f->getInteger('id'), 'n' => $w->count()], $q->orderBy($f->getInteger('id')))),
            static fn (array $row): bool => in_array($row['id'], [1, 5, 10], true),
        ))));

        self::assertEquals([[3, 3], [8, 2]], array_map('array_values', $this->db()->fetchAll(Sql::select(
            'SELECT x.id, x.count(*) OVER (ORDER BY x.k RANGE BETWEEN 1.5 PRECEDING AND 0.5 FOLLOWING) n FROM (FROM f) x WHERE x.id IN (3, 8) ORDER BY x.id',
        ))));
        self::assertEquals([[1, 12], [2, 27], [4, 24]], array_map('array_values', $this->db()->fetchAll(Sql::select(
            'SELECT k, SUM(SUM(id)) OVER (ORDER BY k GROUPS BETWEEN 1 PRECEDING AND 1 FOLLOWING) + 6 s FROM f WHERE k < 5 GROUP BY k ORDER BY k',
        ))));
    }

    private function table(): Table
    {
        return new Table('f', columns: ['id' => Column::integer()->primaryKey(), 'k' => Column::integer()->nullable(), 'd' => Column::date()->nullable(), 'v' => Column::integer()->nullable()]);
    }

    private function db(): Connection
    {
        return new Connection($this->pdo ?? throw new \LogicException('No database.'));
    }

    /** @return list<list<float|null>> of each row: what the test selects */
    private static function byHand(string $kind, ?int $start, ?int $end, ?Exclude $exclude): array
    {
        $by = $kind === 'DAYS' ? 2 : 1;
        $rows = self::ROWS;
        $groups = array_values(array_unique(array_column($rows, $by), SORT_REGULAR));
        $result = [];

        foreach ($rows as $i => $row) {
            $values = [];

            foreach ($rows as $j => $other) {
                $far = match (true) {
                    $kind === 'ROWS' => $j - $i,
                    $kind === 'GROUPS' => (int) array_search($other[$by], $groups, true) - (int) array_search($row[$by], $groups, true),
                    // NULL: at no distance from a value, only on its side; its equals are at it, whatever the bounds
                    $row[$by] === null || $other[$by] === null => $row[$by] === $other[$by] ? 'equal' : ($row[$by] === null ? 'before' : 'after'),
                    default => $other[$by] - $row[$by],
                };
                $in = match ($far) {
                    'equal' => true,
                    'before' => $start === null,
                    'after' => $end === null,
                    default => ($start === null || $far >= $start) && ($end === null || $far <= $end),
                };
                $equal = $kind === 'ROWS' ? $i === $j : $other[$by] === $row[$by];
                $out = match ($exclude) {
                    null => false,
                    Exclude::CurrentRow => $i === $j,
                    Exclude::Group => $equal,
                    Exclude::Ties => $equal && $i !== $j,
                };

                if ($in && !$out) {
                    $values[] = $other[3];
                }
            }

            $known = array_values(array_filter($values, static fn (?int $v): bool => $v !== null));
            $big = array_filter($known, static fn (int $v): bool => $v > 9);
            $result[] = array_map(static fn (int|float|null $v): ?float => $v === null ? null : round((float) $v, 3), [
                $row[0], count($values), count($known), $known === [] ? null : array_sum($known), $known === [] ? null : array_sum($known) / count($known),
                $known === [] ? null : min($known), $known === [] ? null : max($known), $big === [] ? null : array_sum($big),
            ]);
        }

        return $result;
    }
}
