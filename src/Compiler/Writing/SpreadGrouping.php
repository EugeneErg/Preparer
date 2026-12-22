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
        $rewriting = new Rewriting(fn (Plain\Value $v): ?Plain\Value => $this->inItsSets($v));
        $result = clone $s;
        $result->grouping = null;
        $result->list = $rewriting->named($s->list);
        $result->groupBy = [$this->set, ...$rewriting->all($s->groupBy)];
        $result->having = $rewriting->all($s->having);
        $result->orderBy = $rewriting->orders($s->orderBy);
        $result->from[] = new Plain\Join($place, new Plain\Numbers(count($sets)), JoinType::Inner);

        return $result;
    }

    private function inItsSets(Plain\Value $v): ?Plain\Value
    {
        if ($v instanceof Plain\Aggregated) {
            return $v; // it reads the rows as they are
        }

        if ($v instanceof Plain\Applied && $v->call instanceof Call && $v->call->fn === Func::Grouping) {
            return new Plain\InSets($v->of, $this->set, $this->lacking[(string) ($v->arguments[0] ?? null)?->of->identity()][1] ?? [], null);
        }

        [$same, $lacking] = $this->lacking[(string) $v->of->identity()] ?? [null, []];

        return $lacking !== [] && $same == $v ? new Plain\InSets($v->of, $this->set, $lacking, $v) : null;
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
