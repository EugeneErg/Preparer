<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Type\AbstractType;

/**
 * One ROLLUP, CUBE or GROUPING SETS of a GROUP BY.
 *
 * @internal
 */
final readonly class GroupingSets
{
    /** @param list<list<AbstractType>> $steps of ROLLUP and CUBE — what is taken together, of GROUPING SETS — the sets */
    public function __construct(public string $mode, public array $steps)
    {
    }

    /** @return array{string, list<list<AbstractType>>} the mode and its lists: the values of ROLLUP and CUBE, or the sets */
    public function written(): array
    {
        $single = array_filter($this->steps, static fn (array $s): bool => count($s) !== 1) === [];

        return match (true) {
            $this->mode === 'GROUPING SETS' => [$this->mode, $this->steps],
            $single => [$this->mode, [array_merge([], ...$this->steps)]],
            default => ['GROUPING SETS', $this->sets()],
        };
    }

    /**
     * Each grouping of one with each of the others, and all with the plain values.
     *
     * @param list<AbstractType> $plain
     * @param list<self> $groupings
     *
     * @return list<list<AbstractType>>
     */
    public static function product(array $plain, array $groupings): array
    {
        $result = [$plain];

        foreach ($groupings as $grouping) {
            $sets = $grouping->sets();
            $result = array_merge([], ...array_map(static fn (array $a): array => array_map(static fn (array $b): array => [...$a, ...$b], $sets), $result));
        }

        return array_map(self::once(...), $result);
    }

    /**
     * @param list<AbstractType> $values
     *
     * @return list<AbstractType> each once
     */
    public static function once(array $values): array
    {
        $result = [];

        foreach ($values as $value) {
            $result[(string) $value->expression->identity()] ??= $value;
        }

        return array_values($result);
    }

    /** @return list<list<AbstractType>> */
    private function sets(): array
    {
        $n = count($this->steps);

        return match ($this->mode) {
            'ROLLUP' => array_map(fn (int $k): array => array_merge([], ...array_slice($this->steps, 0, $k)), range($n, 0)),
            'CUBE' => array_map(
                fn (int $mask): array => array_merge([], ...array_filter($this->steps, static fn (int $i): bool => ($mask & (1 << ($n - 1 - $i))) !== 0, ARRAY_FILTER_USE_KEY)),
                range((1 << $n) - 1, 0),
            ),
            default => $this->steps,
        };
    }
}
