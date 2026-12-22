<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect\Writing;

use Closure;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

/** @internal */
final readonly class MySqlSelect extends StandardSelect
{
    public function select(SelectParts $parts): string
    {
        return $parts->distinctOn === [] ? parent::select($parts) : $this->firstOfEach($parts);
    }

    /** No DISTINCT ON: the rows numbered within each, the first ones read. The order of the result goes along as columns. */
    private function firstOfEach(SelectParts $parts): string
    {
        $around = $this->dialect->quote(($parts->alias)());
        $list = $parts->list;
        $names = [];

        foreach ($list as $i => $item) {
            // the values of EXISTS and of a scalar subquery have no names
            if (preg_match('/ AS (`(?:[^`]|``)+`)$/D', $item, $name) !== 1) {
                $name = [1 => $this->dialect->quote('v' . $i)];
                $list[$i] = $item . ' AS ' . $name[1];
            }

            $names[] = $around . '.' . $name[1] . ' AS ' . $name[1];
        }

        $order = [];

        foreach ($parts->orderBy as $i => $key) {
            $column = $this->dialect->quote('__o' . ($i + 1));
            $list[] = $key->sql . ' AS ' . $column;
            $order[] = $key->readAs($around . '.' . $column);
        }

        $number = $this->dialect->quote('__n');
        $list[] = 'ROW_NUMBER() OVER (PARTITION BY ' . implode(', ', array_map(static fn (SortKey $key): string => $key->sql, $parts->distinctOn))
            . $this->orderBy(array_map(static fn (SortKey $key): SortKey => $key->written(), $parts->first)) . ') AS ' . $number;
        $rows = $this->write(new SelectParts(
            $list,
            $parts->from,
            $parts->where,
            $parts->groupBy,
            $parts->having,
            [],
            null,
            0,
            '',
            false,
            [],
            [],
            $parts->alias,
        ), '');

        return 'SELECT ' . ($names === [] ? '1' : implode(', ', $names)) . ' FROM (' . $rows . ') AS ' . $around
            . ' WHERE ' . $around . '.' . $number . ' = 1' . $this->orderBy($order) . $this->dialect->limitOffset($parts->limit, $parts->offset);
    }

    public function join(JoinType $type, bool $lateral, bool $conditioned): string
    {
        if ($type === JoinType::Full) {
            throw new PlacementException(PlacementError::JoinTypeNotSupported, 'FULL JOIN.');
        }

        if ($lateral && !$this->dialect->atLeast('8.0.14')) {
            throw new PlacementException(PlacementError::LateralNotSupported, 'The subquery has to be LATERAL here.');
        }

        return parent::join($type, $lateral, $conditioned);
    }

    /** Only WITH ROLLUP, and it would roll up the keys of a joined subquery too. */
    public function writesGrouping(string $mode, bool $withKeys): bool
    {
        return $mode === 'ROLLUP' && !$withKeys;
    }

    public function grouping(string $mode, array $sets, array $keys): string
    {
        return $this->writesGrouping($mode, $keys !== [])
            ? implode(', ', $sets[0]) . ' WITH ROLLUP'
            : throw new PlacementException(PlacementError::FeatureNotSupported, $mode . ': MySQL has only WITH ROLLUP.');
    }

    public function lock(LockMode $mode, LockWait $wait, array $of): string
    {
        return in_array($mode, [LockMode::Update, LockMode::Share], true)
            ? parent::lock($mode, $wait, $of)
            : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('FOR %s %s.', $mode->value, $wait->value));
    }

    /**
     * MySQL before 8.0.31 has no INTERSECT and EXCEPT: the DISTINCT form is written with [NOT] EXISTS and NULL-safe
     * equality, which means the same; the ALL form has no such equivalent (E15).
     */
    public function compared(SetOperator $operator, bool $distinct, array $queries, array $columns, Closure $alias): string
    {
        if ($this->dialect->atLeast('8.0.31')) {
            return parent::compared($operator, $distinct, $queries, $columns, $alias);
        }

        if (!$distinct) {
            throw new PlacementException(PlacementError::FeatureNotSupported, $operator->value . ' ALL.');
        }

        $first = $this->dialect->quote($alias());
        $conditions = [];

        foreach (array_slice($queries, 1) as $query) {
            $other = $this->dialect->quote($alias());
            $same = array_map(fn (string $c): string => $this->dialect->nullSafeEquals($first . '.' . $c, $other . '.' . $c), $columns);
            $conditions[] = ($operator === SetOperator::Except ? 'NOT ' : '')
                . 'EXISTS (SELECT 1 FROM (' . $query . ') AS ' . $other . ' WHERE ' . implode(' AND ', $same) . ')';
        }

        return 'SELECT DISTINCT ' . implode(', ', array_map(static fn (string $c): string => $first . '.' . $c . ' AS ' . $c, $columns))
            . ' FROM (' . $queries[0] . ') AS ' . $first . ' WHERE ' . implode(' AND ', $conditions);
    }

    public function checkWithOnce(): void
    {
        if (!$this->dialect->atLeast('8.0.46')) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'The same rows of a query with randomness, read twice: this version is not known to compute WITH once.');
        }
    }
}
