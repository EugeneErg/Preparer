<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Query\SelectQuery;
use DateTimeImmutable;
use DateTimeInterface;
use Tests\Connection;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Enum\Bounds;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\MultiRange;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\RangeType;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Ranges (docs/ranges.md): PostgreSQL's range types, a JSON value of ours in MySQL — the same answers.
 */
abstract class RangesResultsTestCase extends TestCase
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

    /** A range as text, its ends too: [1,4), empty. */
    private static function show(mixed $value): mixed
    {
        $end = static fn (mixed $v): string => match (true) {
            $v === null => '',
            $v instanceof DateTimeInterface => $v->format('Y-m-d H:i:s'),
            default => (string) (is_scalar($v) ? $v : ''),
        };

        return match (true) {
            is_array($value) => array_map(self::show(...), $value),
            $value instanceof \EugeneErg\Preparer\MultiRange => '{' . implode(',', array_map(self::show(...), $value->ranges)) . '}',
            $value instanceof Range => $value->empty ? 'empty' : $value->bounds->value[0] . $end($value->lower) . ',' . $end($value->upper) . $value->bounds->value[1],
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            default => $value,
        };
    }

    #[TestDox('Ends given as texts are of the type of the column: inserted, changed, in a multirange, of moments')]
    public function testEndsAsTexts(): void
    {
        $t = new Table('r_rows', columns: [
            'id' => Column::integer()->primaryKey(),
            'd' => Column::range(Column::date()),
            'ts' => Column::range(Column::timestamp()),
            'tz' => Column::range(Column::timestampTz()),
            'm' => Column::multirange(Column::date()),
        ]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute((new Rows())->insert($t, [
            'id' => 1, 'd' => Range::of('2026-05-01', '2026-05-04'), 'ts' => Range::of('2026-05-01 10:00:00', null), 'tz' => Range::of('2026-05-01 10:00:00+03:00', null),
            'm' => MultiRange::of(Range::of('2026-05-01', '2026-05-02'), Range::of('2026-05-05', '2026-05-06')),
        ]));
        $this->db()->execute((new Rows())->from($t)->where($t->d->overlaps(Range::of('2026-05-03', '2026-05-09')))->update($t, ['d' => Range::of('2026-06-01', '2026-06-02')]));
        $row = $this->db()->fetchAll(new SelectQuery(['d' => $t->d, 'ts' => $t->ts, 'm' => $t->m, 'tz' => $t->tz->contains(new DateTimeImmutable('2026-05-01 07:00:00+00:00')), 'before' => $t->tz->contains(new DateTimeImmutable('2026-05-01 06:59:59+00:00'))], $t))[0];
        self::assertSame([
            'd' => '[2026-06-01 00:00:00,2026-06-02 00:00:00)', 'ts' => '[2026-05-01 10:00:00,)',
            'm' => '{[2026-05-01 00:00:00,2026-05-02 00:00:00),[2026-05-05 00:00:00,2026-05-06 00:00:00)}', 'tz' => true, 'before' => false,
        ], self::show($row));
        $this->db()->execute(new DropTable([$t]));
    }

    #[TestDox('Ranges of integers, decimals, dates, timestamps: written as PostgreSQL writes them — [1, 3] of integers as [1, 4) — read back as Range, compared, sorted')]
    public function testRanges(): void
    {
        $t = new Table('r_rows', columns: [
            'id' => Column::integer()->primaryKey(),
            'i' => Column::range(Column::integer())->nullable(),
            'n' => Column::range(Column::decimal(10, 2))->nullable(),
            'd' => Column::range(Column::date())->nullable(),
            'ts' => Column::range(Column::dateTime())->nullable(),
        ]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $day = static fn (string $s): DateTimeImmutable => new DateTimeImmutable($s);
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'i' => Range::of(1, 3, Bounds::Closed), 'n' => Range::of('1.5', '2.25', Bounds::OpenClosed),
                'd' => Range::of($day('2026-01-01'), $day('2026-01-31'), Bounds::Closed), 'ts' => Range::of($day('2026-01-01 10:00'), null)],
            ['id' => 2, 'i' => Range::of(3, 3), 'n' => Range::empty(), 'd' => null, 'ts' => null],
            ['id' => 3, 'i' => Range::of(null, 5, Bounds::Closed), 'n' => Range::of('1', '1', Bounds::Closed), 'd' => null, 'ts' => null],
        )));

        self::assertSame([
            ['i' => '[1,4)', 'n' => '(1.50,2.25]', 'd' => '[2026-01-01 00:00:00,2026-02-01 00:00:00)', 'ts' => '[2026-01-01 10:00:00,)'],
            ['i' => 'empty', 'n' => 'empty', 'd' => null, 'ts' => null],
            ['i' => '(,6)', 'n' => '[1.00,1.00]', 'd' => null, 'ts' => null],
        ], self::show($this->db()->fetchAll(new SelectQuery(['i' => $t->i, 'n' => $t->n, 'd' => $t->d, 'ts' => $t->ts], (new Rows())->from($t)->orderBy($t->id)))));

        self::assertSame([
            ['has 3' => true, 'has 4' => false, 'holds' => true, 'within' => true, 'overlaps' => true, 'lower' => 1, 'upper' => 4, 'lower in' => true,
                'upper in' => false, 'no lower' => false, 'empty' => false, 'decimal' => false, 'day' => true],
            ['has 3' => false, 'has 4' => false, 'holds' => false, 'within' => true, 'overlaps' => false, 'lower' => null, 'upper' => null, 'lower in' => false,
                'upper in' => false, 'no lower' => false, 'empty' => true, 'decimal' => false, 'day' => null],
            ['has 3' => true, 'has 4' => true, 'holds' => true, 'within' => false, 'overlaps' => true, 'lower' => null, 'upper' => 6, 'lower in' => false,
                'upper in' => false, 'no lower' => true, 'empty' => false, 'decimal' => false, 'day' => null],
        ], $this->db()->fetchAll(new SelectQuery([
            'has 3' => $t->i->contains(3), 'has 4' => $t->i->contains(4), 'holds' => $t->i->contains(Range::of(2, 3)), 'within' => $t->i->within(Range::of(0, 10)),
            'overlaps' => $t->i->overlaps(Range::of(3, 10)), 'lower' => $t->i->lower(), 'upper' => $t->i->upper(), 'lower in' => $t->i->lowerIn(),
            'upper in' => $t->i->upperIn(), 'no lower' => $t->i->lowerEndless(), 'empty' => $t->i->isEmpty(), 'decimal' => $t->n->contains('1.5'),
            'day' => $t->d->contains($day('2026-01-31')),
        ], (new Rows())->from($t)->orderBy($t->id))));

        // the empty first, then by the lower end — none first
        self::assertSame([['id' => 2], ['id' => 3], ['id' => 1]], $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->orderBy($t->i))));
        // [1, 3] and [1, 4) of integers: one range
        self::assertSame([['id' => 1]], $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($t->i->equals(RangeType::make(1, 4))))));

        $columns = $this->db()->schema()->table('r_rows')?->getColumns() ?? [];
        self::assertSame([TypeKind::Range, TypeKind::Integer, TypeKind::Decimal, TypeKind::Date, TypeKind::DateTime], [
            $columns['i']->type->kind, $columns['i']->type->element?->kind, $columns['n']->type->element?->kind, $columns['d']->type->element?->kind, $columns['ts']->type->element?->kind,
        ]);

        try {
            $this->db()->fetchAll(new SelectQuery(['x' => RangeType::make(5, 1)]));
            self::fail('A range of a lower end after its upper was made.');
        } catch (QueryException $e) {
            self::assertStringContainsString('range lower bound must be less than or equal to range upper bound', $e->getMessage());
        }
    }

    #[TestDox('A range of moments: its ends the same moments in a session of any zone')]
    public function testMoments(): void
    {
        $t = new Table('r_moments', columns: ['id' => Column::integer()->primaryKey(), 'm' => Column::range(Column::dateTime(timeZone: true))->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new InsertQuery($t, new Values(['id' => 1, 'm' => Range::of(new DateTimeImmutable('2026-01-01 00:00+03:00'), new DateTimeImmutable('2026-01-02 00:00+00:00'))])));
        $row = $this->db()->fetchAll(new SelectQuery([
            'm' => $t->m, 'lower' => $t->m->lower(), 'has' => $t->m->contains(new DateTimeImmutable('2025-12-31 23:30+03:00')),
        ], (new Rows())->from($t)))[0] ?? [];
        $utc = static fn (mixed $v): string => $v instanceof DateTimeImmutable ? $v->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : 'not a date';
        $range = $row['m'] ?? null;

        self::assertInstanceOf(Range::class, $range);
        self::assertSame(['2025-12-31 21:00:00', '2026-01-02 00:00:00', '2025-12-31 21:00:00', false], [$utc($range->lower), $utc($range->upper), $utc($row['lower'] ?? null), $row['has'] ?? null]);
    }

    #[TestDox('Before, after, adjacent, no further right or left; union, intersection, difference — and the two that are not one range fail')]
    public function testOperations(): void
    {
        $int = static fn (?int $a, ?int $b, Bounds $bounds = Bounds::ClosedOpen): RangeType => RangeType::make($a, $b, $bounds, \EugeneErg\Preparer\Schema\ColumnType::integer());
        $num = static fn (?string $a, ?string $b, Bounds $bounds = Bounds::ClosedOpen): RangeType => RangeType::make($a, $b, $bounds, \EugeneErg\Preparer\Schema\ColumnType::decimal(10, 2));
        $day = static fn (string $a, ?string $b): RangeType => RangeType::make(new DateTimeImmutable($a), $b === null ? null : new DateTimeImmutable($b), Bounds::ClosedOpen, \EugeneErg\Preparer\Schema\ColumnType::date());
        $moment = static fn (string $a, string $b): RangeType => RangeType::make(new DateTimeImmutable($a), new DateTimeImmutable($b), Bounds::ClosedOpen, \EugeneErg\Preparer\Schema\ColumnType::dateTime(timeZone: true));

        self::assertSame([[
            'before' => true, 'touching is not before' => false, 'after' => true, 'no ends' => true, 'empty' => false,
            'adjacent' => true, 'both in' => false, 'one in' => true, 'ends not after' => true, 'ends after' => false, 'starts not before' => true, 'starts before' => false,
        ]], $this->db()->fetchAll(new SelectQuery([
            'before' => $int(1, 3)->before($int(3, 5)), 'touching is not before' => $int(1, 4)->before($int(3, 5)), 'after' => $int(5, 6)->after($int(1, 5)),
            'no ends' => $int(null, 3)->before($int(5, null)), 'empty' => $int(1, 1)->before($int(5, 6)),
            'adjacent' => $int(1, 3)->adjacent($int(3, 5)), 'both in' => $num('1', '3', Bounds::Closed)->adjacent($num('3', '5', Bounds::Closed)),
            'one in' => $num('1', '3')->adjacent($num('3', '5', Bounds::Closed)), 'ends not after' => $int(1, 3)->endsNotAfter($int(2, 4)),
            'ends after' => $int(1, 5)->endsNotAfter($int(2, 4)), 'starts not before' => $int(3, 5)->startsNotBefore($int(2, 4)), 'starts before' => $int(1, 5)->startsNotBefore($int(2, 4)),
        ])));

        self::assertSame([[
            'union' => '[1,5)', 'union of bounds' => '[1.00,5.00]', 'endless' => '(,)', 'with empty' => '[5,6)', 'intersection' => '[3,5)', 'nothing common' => 'empty',
            'cut right' => '[1.00,3.00)', 'cut left' => '(3.00,5.00]', 'all taken' => 'empty', 'apart' => '[1,5)', 'one point' => '[1.00,1.00]',
            'days' => '[2026-01-01 00:00:00,2026-01-15 00:00:00)', 'moments' => '[2026-01-01 00:00:00,2026-01-01 12:00:00)',
        ]], self::show($this->db()->fetchAll(new SelectQuery([
            'union' => $int(1, 3)->union($int(3, 5)), 'union of bounds' => $num('1', '3')->union($num('2', '5', Bounds::OpenClosed)),
            'endless' => $int(null, 5)->union($int(3, null)), 'with empty' => $int(1, 1)->union($int(5, 6)),
            'intersection' => $int(1, 5)->intersect($int(3, 9)), 'nothing common' => $int(1, 3)->intersect($int(5, 9)),
            'cut right' => $num('1', '5')->minus($num('3', '9')), 'cut left' => $num('1', '5', Bounds::Closed)->minus($num('0', '3', Bounds::Closed)),
            'all taken' => $int(1, 5)->minus($int(0, 9)), 'apart' => $int(1, 5)->minus($int(7, 9)), 'one point' => $num('1', '5', Bounds::Closed)->minus($num('1', '5', Bounds::OpenClosed)),
            'days' => $day('2026-01-01', '2026-02-01')->minus($day('2026-01-15', null)),
            'moments' => $moment('2026-01-01 00:00Z', '2026-01-02 00:00Z')->intersect($moment('2025-12-31 00:00Z', '2026-01-01 15:00+03:00')),
        ]))));

        foreach ([
            'union' => $int(1, 3)->union($int(4, 5)),
            'difference' => $int(1, 9)->minus($int(4, 5)),
        ] as $what => $range) {
            try {
                $this->db()->fetchAll(new SelectQuery(['x' => $range]));
                self::fail("A range $what of two pieces was made.");
            } catch (QueryException $e) {
                self::assertStringContainsString("result of range $what would not be contiguous", $e->getMessage());
            }
        }
    }

    #[TestDox('Decimals of no set digits — numrange, ARRAY[1.5, 2] — come back without zeros after the point in both databases, as do their ends, elements and what is counted from them')]
    public function testUnscaled(): void
    {
        $this->db()->execute(Sql::statement('DROP TABLE IF EXISTS r_num'));
        $this->db()->execute(Sql::statement('CREATE TABLE r_num (id integer NOT NULL, r numrange NULL)'));
        $t = $this->db()->schema()->table('r_num') ?? throw new \LogicException('No table.');
        $this->db()->execute(Sql::statement("INSERT INTO {$t} (id, r) VALUES (1, numrange(1.25, 3)), (2, numrange(0.5, 2, '[]') + numrange(2, 4.75))"));

        self::assertSame([
            ['r' => '[1.25,3)', 'lower' => '1.25', 'upper' => '3', 'twice' => '2.5', 'a' => ['1.5', '2'], 'first' => '1.5', 'total' => '3.5'],
            ['r' => '[0.5,4.75)', 'lower' => '0.5', 'upper' => '4.75', 'twice' => '1', 'a' => ['1.5', '2'], 'first' => '1.5', 'total' => '3.5'],
        ], self::show($this->db()->fetchAll(Sql::select("SELECT {$t}.r, lower({$t}.r) AS lower, upper({$t}.r) AS upper, lower({$t}.r) * 2 AS twice,
            ARRAY[1.5, 2] AS a, (ARRAY[1.5, 2])[1] AS first, (ARRAY[1.5, 2])[1] + (ARRAY[1.5, 2])[2] AS total FROM {$t} ORDER BY {$t}.id"))));
        self::assertSame([['x' => '1.5'], ['x' => '2']], $this->db()->fetchAll(Sql::select('SELECT u.x FROM UNNEST(ARRAY[1.5, 2]) AS u(x)')));
    }

    #[TestDox('Multiranges: written in any order, read back as the databases keep them — in order, joined, none empty; contains, within, overlaps, union, intersection, difference that leaves two, ends, sorting')]
    public function testMultiranges(): void
    {
        $t = new Table('r_multi', columns: [
            'id' => Column::integer()->primaryKey(),
            'm' => Column::multirange(Column::integer())->nullable(),
            'n' => Column::multirange(Column::decimal(10, 2))->nullable(),
            'w' => Column::multirange(Column::dateTime(timeZone: true))->nullable(),
        ]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $at = static fn (string $s): DateTimeImmutable => new DateTimeImmutable($s);
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'm' => MultiRange::of(Range::of(5, 8), Range::of(1, 3), Range::of(3, 4)), 'n' => MultiRange::of(Range::of('1.5', '2', Bounds::Closed), Range::of('2', '3', Bounds::Open)),
                'w' => MultiRange::of(Range::of($at('2026-01-01 12:00+03:00'), $at('2026-01-01 10:00Z')), Range::of($at('2026-01-01 08:00Z'), $at('2026-01-01 09:30Z')))],
            ['id' => 2, 'm' => MultiRange::empty(), 'n' => MultiRange::of(Range::of(null, '0'), Range::empty()), 'w' => null],
            ['id' => 3, 'm' => MultiRange::of(Range::of(1, 9)), 'n' => null, 'w' => null],
        )));

        self::assertSame([
            ['m' => '{[1,4),[5,8)}', 'n' => '{[1.50,3.00)}'],
            ['m' => '{}', 'n' => '{(,0.00)}'],
            ['m' => '{[1,9)}', 'n' => null],
        ], self::show($this->db()->fetchAll(new SelectQuery(['m' => $t->m, 'n' => $t->n], (new Rows())->from($t)->orderBy($t->id)))));

        $utc = static fn (mixed $v): string => $v instanceof DateTimeImmutable ? $v->setTimezone(new \DateTimeZone('UTC'))->format('H:i') : 'not a date';
        $w = $this->db()->fetchAll(new SelectQuery(['w' => $t->w], (new Rows())->from($t)->where($t->id->equals(1))))[0]['w'] ?? null;
        self::assertInstanceOf(MultiRange::class, $w);
        self::assertSame([['08:00', '10:00']], array_map(static fn (Range $r): array => [$utc($r->lower), $utc($r->upper)], $w->ranges));

        self::assertSame([
            ['minus' => '{[1,4),[6,8)}', 'union' => '{[0,4),[5,10)}', 'inter' => '{[2,4),[5,6)}', 'has 7' => true, 'has 4' => false, 'holds' => true, 'within' => true,
                'overlaps' => true, 'lower' => 1, 'upper' => 8, 'empty' => false, 'same' => true],
            ['minus' => '{}', 'union' => '{[0,1),[8,10)}', 'inter' => '{}', 'has 7' => false, 'has 4' => false, 'holds' => false, 'within' => true,
                'overlaps' => false, 'lower' => null, 'upper' => null, 'empty' => true, 'same' => false],
            ['minus' => '{[1,4),[6,9)}', 'union' => '{[0,10)}', 'inter' => '{[2,6)}', 'has 7' => true, 'has 4' => true, 'holds' => true, 'within' => true,
                'overlaps' => true, 'lower' => 1, 'upper' => 9, 'empty' => false, 'same' => false],
        ], self::show($this->db()->fetchAll(new SelectQuery([
            'minus' => $t->m->minus(Range::of(4, 6)), 'union' => $t->m->union(MultiRange::of(Range::of(8, 10), Range::of(0, 1))), 'inter' => $t->m->intersect(Range::of(2, 6)),
            'has 7' => $t->m->contains(7), 'has 4' => $t->m->contains(4), 'holds' => $t->m->contains(Range::of(1, 3)), 'within' => $t->m->within(Range::of(0, 10)),
            'overlaps' => $t->m->overlaps(Range::of(3, 5)), 'lower' => $t->m->lower(), 'upper' => $t->m->upper(), 'empty' => $t->m->isEmpty(),
            'same' => $t->m->equals(\EugeneErg\Preparer\Type\MultiRangeType::value(MultiRange::of(Range::of(1, 4), Range::of(5, 8)), \EugeneErg\Preparer\Schema\ColumnType::integer())),
        ], (new Rows())->from($t)->orderBy($t->id)))));

        // what a range cannot answer, its multirange can
        self::assertSame([['x' => '{[1,4),[5,9)}']], self::show($this->db()->fetchAll(new SelectQuery(['x' => RangeType::make(1, 9)->multi()->minus(Range::of(4, 5))]))));
        // {} first, then range by range
        self::assertSame([['id' => 2], ['id' => 1], ['id' => 3]], $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->orderBy($t->m))));

        $columns = $this->db()->schema()->table('r_multi')?->getColumns() ?? [];
        self::assertSame([TypeKind::MultiRange, TypeKind::Integer], [$columns['m']->type->kind, $columns['m']->type->element?->kind]);
    }

    #[TestDox('Multiranges, step 2: before, after, adjacent, no further right or left; range_merge; RANGE_AGG of ranges and multiranges, with a filter; UNNEST of a multirange')]
    public function testMultirangeAggregates(): void
    {
        $t = new Table('r_magg', columns: [
            'id' => Column::integer()->primaryKey(),
            'g' => Column::integer(),
            'r' => Column::range(Column::integer())->nullable(),
            'm' => Column::multirange(Column::integer())->nullable(),
        ]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'g' => 1, 'r' => Range::of(1, 3), 'm' => MultiRange::of(Range::of(1, 3), Range::of(5, 8))],
            ['id' => 2, 'g' => 1, 'r' => Range::of(2, 5), 'm' => MultiRange::of(Range::of(10, 12))],
            ['id' => 3, 'g' => 1, 'r' => Range::of(7, 9), 'm' => MultiRange::empty()],
            ['id' => 4, 'g' => 2, 'r' => null, 'm' => null],
        )));

        self::assertSame([
            ['before' => true, 'after' => true, 'adjacent' => true, 'ends' => true, 'starts' => true, 'merged' => '[1,8)'],
            ['before' => false, 'after' => true, 'adjacent' => true, 'ends' => false, 'starts' => true, 'merged' => '[10,12)'],
            ['before' => false, 'after' => false, 'adjacent' => false, 'ends' => false, 'starts' => false, 'merged' => 'empty'],
            ['before' => null, 'after' => null, 'adjacent' => null, 'ends' => null, 'starts' => null, 'merged' => null],
        ], self::show($this->db()->fetchAll(new SelectQuery([
            'before' => $t->m->before(Range::of(9, 10)), 'after' => $t->m->after(Range::of(0, 1)), 'adjacent' => $t->m->adjacent(Range::of(8, 10)),
            'ends' => $t->m->endsNotAfter(Range::of(0, 8)), 'starts' => $t->m->startsNotBefore(Range::of(1, 2)), 'merged' => $t->m->merge(),
        ], (new Rows())->from($t)->orderBy($t->id)))));

        $q = (new Rows())->from($t)->groupBy($t->g)->orderBy($t->g);
        self::assertSame([
            ['g' => 1, 'ranges' => '{[1,5),[7,9)}', 'multiranges' => '{[1,3),[5,8),[10,12)}', 'some' => '{[2,5),[7,9)}'],
            ['g' => 2, 'ranges' => null, 'multiranges' => null, 'some' => null],
        ], self::show($this->db()->fetchAll(new SelectQuery([
            'g' => $t->g, 'ranges' => $q->rangeAgg($t->r), 'multiranges' => $q->rangeAgg($t->m), 'some' => $q->rangeAgg($t->r, $t->id->greater(1)),
        ], $q))));

        $u = Unnest::ranges($t->m);
        self::assertSame([
            ['id' => 1, 'range' => '[1,3)', 'n' => 1, 'lower' => 1],
            ['id' => 1, 'range' => '[5,8)', 'n' => 2, 'lower' => 5],
            ['id' => 2, 'range' => '[10,12)', 'n' => 1, 'lower' => 10],
        ], self::show($this->db()->fetchAll(new SelectQuery([
            'id' => $t->id, 'range' => $u->value(), 'n' => $u->ordinality(), 'lower' => $u->value()->lower(),
        ], (new Rows())->from($t)->from($u)->orderBy($t->id)->orderBy($u->ordinality())))));

        // the same in the string syntax
        self::assertSame([
            ['id' => 1, 'b' => true, 'adj' => true, 'whole' => '[1,8)'],
            ['id' => 2, 'b' => false, 'adj' => true, 'whole' => '[10,12)'],
            ['id' => 3, 'b' => false, 'adj' => false, 'whole' => 'empty'],
            ['id' => 4, 'b' => null, 'adj' => null, 'whole' => null],
        ], self::show($this->db()->fetchAll(Sql::select("SELECT {$t}.id, {$t}.m << int4range(9, 10) AS b, {$t}.m -|- int4range(8, 10) AS adj, range_merge({$t}.m) AS whole FROM {$t} ORDER BY {$t}.id"))));
        self::assertSame([['g' => 1, 'rs' => '{[1,5),[7,9)}', 'some' => '{[2,5),[7,9)}'], ['g' => 2, 'rs' => null, 'some' => null]],
            self::show($this->db()->fetchAll(Sql::select("SELECT {$t}.g, range_agg({$t}.r) AS rs, range_agg({$t}.r) FILTER (WHERE {$t}.id > 1) AS some FROM {$t} GROUP BY {$t}.g ORDER BY {$t}.g"))));
        self::assertSame([['id' => 1, 'r' => '[1,3)', 'n' => 1], ['id' => 1, 'r' => '[5,8)', 'n' => 2], ['id' => 2, 'r' => '[10,12)', 'n' => 1]],
            self::show($this->db()->fetchAll(Sql::select("SELECT {$t}.id, u.r, u.n FROM {$t}, UNNEST({$t}.m) WITH ORDINALITY AS u(r, n) ORDER BY {$t}.id, u.n"))));
    }

    #[TestDox('Multiranges in the string syntax: int4multirange(…), multirange(r), @>, <@, &&, +, -, lower, isempty — and in CREATE TABLE')]
    public function testMultirangeSyntax(): void
    {
        $this->db()->execute(Sql::statement('DROP TABLE IF EXISTS r_mtext'));
        $this->db()->execute(Sql::statement('CREATE TABLE r_mtext (id integer NOT NULL, m int4multirange NULL)'));
        $t = $this->db()->schema()->table('r_mtext') ?? throw new \LogicException('No table.');
        $this->db()->execute(Sql::statement("INSERT INTO {$t} (id, m) VALUES (1, int4multirange(int4range(5, 8), int4range(1, 3))), (2, int4multirange())"));

        self::assertSame([
            ['id' => 2, 'm' => '{}', 'has' => false, 'inside' => false, 'overlaps' => false, 'cut' => '{}', 'joined' => '{[3,5)}', 'lower' => null, 'empty' => true],
            ['id' => 1, 'm' => '{[1,3),[5,8)}', 'has' => true, 'inside' => false, 'overlaps' => true, 'cut' => '{[1,2),[6,8)}', 'joined' => '{[1,8)}', 'lower' => 1, 'empty' => false],
        ], self::show($this->db()->fetchAll(Sql::select("SELECT {$t}.id, {$t}.m, {$t}.m @> 2 AS has, int4range(0, 9) <@ {$t}.m AS inside, {$t}.m && int4range(2, 6) AS overlaps,
            {$t}.m - int4range(2, 6) AS cut, {$t}.m + multirange(int4range(3, 5)) AS joined, lower({$t}.m) AS lower, isempty({$t}.m) AS empty FROM {$t} ORDER BY {$t}.m"))));
    }

    #[TestDox('Ranges in the string syntax: int4range(1, 3, \'[]\'), @>, <@, &&, lower, upper, isempty — and in CREATE TABLE')]
    public function testStringSyntax(): void
    {
        $this->db()->execute(Sql::statement('DROP TABLE IF EXISTS r_text'));
        $this->db()->execute(Sql::statement('CREATE TABLE r_text (id integer NOT NULL, r int4range NULL, d daterange NULL)'));
        $t = $this->db()->schema()->table('r_text') ?? throw new \LogicException('No table.');
        $this->db()->execute(Sql::statement("INSERT INTO {$t} (id, r, d) VALUES (1, int4range(1, 3, '[]'), daterange(CAST('2026-01-01' AS date), NULL)), (2, int4range(5, 5), NULL)"));

        self::assertSame([
            ['id' => 2, 'has' => false, 'overlaps' => false, 'inside' => true, 'small' => true, 'ahead' => false, 'touches' => false, 'joined' => '[4,6)', 'lower' => null, 'upper' => null, 'empty' => true, 'open' => null, 'r' => 'empty'],
            ['id' => 1, 'has' => true, 'overlaps' => true, 'inside' => true, 'small' => false, 'ahead' => true, 'touches' => true, 'joined' => '[2,6)', 'lower' => 1, 'upper' => 4, 'empty' => false, 'open' => true, 'r' => '[1,4)'],
        ], self::show($this->db()->fetchAll(Sql::select("SELECT {$t}.id, {$t}.r @> 2 AS has, {$t}.r && int4range(3, 9) AS overlaps, int4range(0, 10) @> {$t}.r AS inside,
            {$t}.r <@ int4range(0, 2) AS small, {$t}.r << int4range(9, 10) AS ahead, {$t}.r -|- int4range(4, 6) AS touches, ({$t}.r + int4range(4, 6)) * int4range(2, 9) AS joined, lower({$t}.r) AS lower, upper({$t}.r) AS upper, isempty({$t}.r) AS empty, upper_inf({$t}.d) AS open, {$t}.r
            FROM {$t} ORDER BY {$t}.r"))));
    }
}
