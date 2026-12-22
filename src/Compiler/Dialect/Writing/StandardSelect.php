<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect\Writing;

use Closure;
use EugeneErg\Preparer\Compiler\Dialect\Dialect;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

/**
 * SELECT as the standard has it, where the databases agree.
 *
 * @internal
 */
abstract readonly class StandardSelect implements SelectWriter
{
    public function __construct(protected Dialect $dialect)
    {
    }

    public function select(SelectParts $parts): string
    {
        return $this->write($parts, $parts->distinct ? 'DISTINCT ' : '');
    }

    protected function write(SelectParts $parts, string $distinct): string
    {
        return 'SELECT ' . $distinct . ($parts->list === [] ? '1' : implode(', ', $parts->list))
            . $parts->from
            . ($parts->where === '' ? '' : ' WHERE ' . $parts->where)
            . ($parts->groupBy === [] ? '' : ' GROUP BY ' . implode(', ', $parts->groupBy))
            . ($parts->having === '' ? '' : ' HAVING ' . $parts->having)
            . $this->orderBy($parts->orderBy)
            . $this->dialect->limitOffset($parts->limit, $parts->offset)
            . $parts->lock;
    }

    /** @param list<SortKey> $keys */
    protected function orderBy(array $keys): string
    {
        return $keys === [] ? '' : ' ORDER BY ' . implode(', ', array_map($this->dialect->orderItem(...), $keys));
    }

    public function join(JoinType $type, bool $lateral, bool $conditioned): string
    {
        if ($lateral && in_array($type, [JoinType::Right, JoinType::Full], true)) {
            throw new PlacementException(PlacementError::LateralNotSupported, 'The subquery has to be LATERAL here.');
        }

        return match ($type) {
            JoinType::Inner => $conditioned || $lateral ? 'INNER JOIN' : 'CROSS JOIN',
            JoinType::Left, JoinType::Correlate => 'LEFT JOIN',
            JoinType::Right => 'RIGHT JOIN',
            JoinType::Full => 'FULL JOIN',
        } . ($lateral ? ' LATERAL' : '');
    }

    public function grouping(string $mode, array $sets, array $keys): string
    {
        $list = array_map(static fn (array $set): string => '(' . implode(', ', $set) . ')', $sets);

        return implode(', ', [...$keys, $mode === 'GROUPING SETS' ? $mode . ' (' . implode(', ', $list) . ')' : $mode . ' ' . $list[0]]);
    }

    public function writesGrouping(string $mode, bool $withKeys): bool
    {
        return true;
    }

    public function lock(LockMode $mode, LockWait $wait, array $of): string
    {
        return ' FOR ' . $mode->value
            . ($of === [] ? '' : ' OF ' . implode(', ', $of))
            . ($wait === LockWait::Wait ? '' : ' ' . $wait->value);
    }

    public function compared(SetOperator $operator, bool $distinct, array $queries, array $columns, Closure $alias): string
    {
        return implode(' ' . $operator->value . ($distinct ? ' ' : ' ALL '), $queries);
    }

    public function checkWithOnce(): void
    {
    }
}
