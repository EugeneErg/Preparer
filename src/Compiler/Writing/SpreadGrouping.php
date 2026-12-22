<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Expression\Function\Call;

/**
 * CUBE, GROUPING SETS where the database lacks them: an ordinary query → an ordinary query. Each row is read once per set —
 * CROSS JOIN (1, 2, …) AS k — and grouped by k and the values, a value outside set k being NULL. The rows are read once, so
 * randomness in them cannot differ between sets.
 *
 * @internal
 */
final class SpreadGrouping
{
    /** @var array<string, array{Plain\Value, list<int>}> */
    private array $lacking = [];

    private Plain\Column $set;

    public function spread(Plain\Select $s): Plain\Select
    {
        [$mode, $sets] = $s->grouping ?? throw new \LogicException('Nothing to spread.');
        $values = $sets[0] ?? [];
        $sets = match ($mode) {
            'ROLLUP' => array_map(static fn (int $n): array => array_slice($values, 0, $n), range(count($values), 0)),
            'CUBE' => self::subsets($values),
            default => $sets,
        };

        foreach ($s->groupBy as $value) {
            $id = (string) $value->of->identity();
            $this->lacking[$id] = [$value, array_values(array_filter(range(1, count($sets)), static fn (int $k): bool => array_filter(
                $sets[$k - 1],
                static fn (Plain\Value $v): bool => $v->of->identity() === $id,
            ) === []))];
        }

        $place = new Plain\Place('gs1');
        $this->set = new Plain\Column(new \EugeneErg\Preparer\Expression\Literal(1), $place, 'k');
        $result = clone $s;
        $result->grouping = null;
        $result->list = array_map(fn (Plain\Value $v): Plain\Value => $this->value($v), $s->list);
        $result->groupBy = [$this->set, ...$this->all($s->groupBy)];
        $result->having = $this->all($s->having);
        $result->orderBy = $this->orders($s->orderBy);
        $result->from[] = new Plain\Join($place, new Plain\Numbers(count($sets)), JoinType::Inner);

        return $result;
    }

    private function value(Plain\Value $v): Plain\Value
    {
        if ($v instanceof Plain\Applied && $v->call instanceof Call && $v->call->fn === Func::Grouping) {
            return new Plain\InSets($v->of, $this->set, $this->lacking[(string) ($v->arguments[0] ?? null)?->of->identity()][1] ?? [], null);
        }

        [$same, $lacking] = $this->lacking[(string) $v->of->identity()] ?? [null, []];

        if ($lacking !== [] && $same == $v) {
            return new Plain\InSets($v->of, $this->set, $lacking, $v);
        }


        return match (true) { // an aggregate reads the rows as they are
            $v instanceof Plain\Applied => new Plain\Applied($v->call, $this->all($v->arguments)),
            $v instanceof Plain\ZeroIfNull => new Plain\ZeroIfNull($this->value($v->value)),
            $v instanceof Plain\Windowed => new Plain\Windowed($v->function, $this->all($v->arguments), $v->default === null ? null : $this->value($v->default), $this->all($v->partition), $this->orders($v->order)),
            $v instanceof Plain\Nested => new Plain\Nested($v->of, $this->inside($v->select), $v->value === null ? null : $this->value($v->value)),
            default => $v,
        };
    }

    /**
     * @param list<Plain\Value> $values
     *
     * @return list<Plain\Value>
     */
    private function all(array $values): array
    {
        return array_map(fn (Plain\Value $v): Plain\Value => $this->value($v), $values);
    }

    /**
     * @param list<Plain\Order> $orders
     *
     * @return list<Plain\Order>
     */
    private function orders(array $orders): array
    {
        return array_map(fn (Plain\Order $o): Plain\Order => new Plain\Order($this->value($o->value), $o->descending, $o->nulls), $orders);
    }

    /** A subquery that reads the grouped values: as they are in this set. */
    private function inside(Plain\Select $s): Plain\Select
    {
        $result = clone $s;
        $result->list = array_map(fn (Plain\Value $v): Plain\Value => $this->value($v), $s->list);
        [$result->where, $result->groupBy, $result->having] = [$this->all($s->where), $this->all($s->groupBy), $this->all($s->having)];
        [$result->orderBy, $result->distinctOn, $result->first] = [$this->orders($s->orderBy), $this->all($s->distinctOn), $this->orders($s->first)];
        $result->from = array_map(fn (Plain\Join $j): Plain\Join => new Plain\Join(
            $j->place,
            $j->source instanceof Plain\Select ? $this->inside($j->source) : $j->source,
            $j->type,
            $j->lateral,
            $this->all($j->on),
        ), $s->from);

        return $result;
    }

    /**
     * @param list<Plain\Value> $values
     *
     * @return list<list<Plain\Value>> every subset, the whole first and () last
     */
    private static function subsets(array $values): array
    {
        $result = [];
        $n = count($values);

        for ($mask = (1 << $n) - 1; $mask >= 0; $mask--) {
            $result[] = array_values(array_filter($values, static fn (int $i): bool => ($mask & (1 << ($n - 1 - $i))) !== 0, ARRAY_FILTER_USE_KEY));
        }

        return $result;
    }
}
