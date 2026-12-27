<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\MonthsType;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Source\Series;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Value\Intervals;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\ArrayType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Type\MultiRangeType;

/**
 * FROM: what is read, and how one is joined to another.
 *
 * @internal
 */
final class SourceBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    /** @param callable(Source, ?BooleanType, JoinType): mixed $add */
    public function sources(Node $node, Scope $scope, callable $add): void
    {
        $first = $this->tree->first($node, 'source', false);

        if ($first === null) {
            return;
        }

        $add($this->source($first, $scope), null, JoinType::Inner);

        foreach ($this->tree->all($node, 'join') as $join) {
            $this->join($join, $scope, $add);
        }
    }

    /** @param callable(Source, ?BooleanType, JoinType): mixed $add */
    public function join(Node $node, Scope $scope, callable $add): void
    {
        if (($natural = $node->get('natural')) instanceof Token) {
            throw $this->tree->error($natural, 'NATURAL JOIN joins by whatever names the tables share today: write JOIN x USING (id).');
        }

        $type = $node->get('type');
        $joinType = match ($type instanceof Token ? strtolower($type->value) : 'inner') {
            'inner', 'cross' => JoinType::Inner,
            'left' => JoinType::Left,
            'right' => JoinType::Right,
            'full' => JoinType::Full,
            'correlate' => JoinType::Correlate,
            default => throw $this->tree->error($node, 'Unknown join.'),
        };
        $before = $scope->sources;
        $source = $this->source($this->tree->first($node, 'source'), $scope);
        $on = $this->tree->first($node, 'on', false);
        $common = $this->tree->first($node, 'common', false);
        $condition = match (true) {
            $on !== null => $this->builder->expressions->condition($on, $scope),
            $common !== null => $this->using($common, $before, $source, $joinType, $scope),
            default => null,
        };

        $this->conditioned($node, $condition !== null, $joinType, $source, $before, $scope);

        if (($word = $node->get('correlateJoin')) instanceof Token) {
            $this->tree->canonical($word, 'CORRELATE x ON …');
        }

        // the rows of each row: what o.count() counts and EXISTS o asks of
        if ($joinType === JoinType::Correlate && ($rows = Rows::attached($source, $condition)) !== $source) {
            $scope->correlated($source, $rows);
            $add($rows, $condition, $joinType);

            return;
        }

        // CORRELATE (FROM orders o WHERE …): o.count() is of these rows
        if ($joinType === JoinType::Correlate && $source->getOrigin() === null && count($source->getJoins()) === 1
            && !$source->getJoins()[0]->source instanceof Rows && !Walk::aggregates($source)) {
            $scope->correlated($source->getJoins()[0]->source, $source);
        }

        $add($source, $condition, $joinType);
    }

    /**
     * As the standard has it, every join says its condition, and only CROSS JOIN and a comma are each row with each. Ours:
     * a subquery that reads the tables beside it has said the condition itself.
     *
     * @param list<Source> $before
     */
    private function conditioned(Node $node, bool $given, JoinType $type, Source $source, array $before, Scope $scope): void
    {
        $word = $node->get('type');
        $cross = $word instanceof Token && in_array(strtolower($word->value), ['cross', ','], true);

        // a view read back is written as its database writes it: MySQL's JOIN without ON is its CROSS JOIN
        if ($this->tree->native || $type === JoinType::Correlate) {
            return;
        }

        if ($cross && $given) {
            throw $this->tree->error($node, 'CROSS JOIN is each row with each: with a condition write JOIN … ON.');
        }

        if (!$cross && !$given && !Link::between($source, $before, $scope->parent)) {
            throw $this->tree->error($node, 'JOIN without a condition: write ON or USING, or CROSS JOIN for each row with each.');
        }
    }

    /**
     * USING (a, b), as the standard has it: each name is one column of the left side — two of them are ambiguous — and one
     * of the right; after it the name alone is the one of both.
     *
     * @param list<Source> $left
     */
    private function using(Node $node, array $left, Source $right, JoinType $type, Scope $scope): BooleanType
    {
        $condition = null;

        foreach ($this->tree->tokens($node, 'name') as $token) {
            $name = $this->tree->unquote($token->value);
            $a = $this->builder->names->among($token, $name, $left, $scope->common)
                ?? throw $this->tree->error($token, sprintf('USING (%1$s): nothing on the left has a column "%1$s".', $name));
            $b = $this->builder->names->among($token, $name, [$right], [])
                ?? throw $this->tree->error($token, sprintf('USING (%1$s): the joined source has no column "%1$s".', $name));
            $equal = new BooleanType($this->builder->comparisons->comparison($node, '=', $a, $b));
            $condition = $condition === null ? $equal : $condition->and($equal);
            // the side that always has a row says the value; of FULL JOIN — whichever is there
            $scope->common[strtolower($name)] = new CommonColumn($name, match ($type) {
                JoinType::Right => $b,
                JoinType::Full => new Coalesce($a, $b),
                default => $a,
            }, [...($scope->common[strtolower($name)]->of ?? array_values(array_filter($left, fn (Source $s): bool => $this->builder->names->has($s, $name) !== false))), $right]);
        }

        return $condition ?? throw $this->tree->error($node, 'USING names the columns.');
    }

    private function source(Node $node, Scope $scope): Source
    {
        if (($lateral = $node->get('lateral')) instanceof Token) {
            throw $this->tree->error($lateral, 'LATERAL is not needed: JOIN (FROM … WHERE …) x reads the tables before it as it is.');
        }

        $this->tree->notOnly($node);
        $first = $node->children[0];
        $alias = $this->tree->aliasOf($node);

        if ($first instanceof Node && $first->name === 'unnest') {
            $source = $this->unnest($first, $scope);
            $alias = $this->tree->unquote($this->tree->token($this->tree->first($first, 'unnestAlias'), 'name')->value);
        } elseif ($first instanceof Node && $first->name === 'jsonEach') {
            $source = $this->members($first, $scope);
            $alias = $this->tree->unquote($this->tree->token($this->tree->first($first, 'unnestAlias'), 'name')->value);
        } elseif ($first instanceof Node && $first->name === 'jsonTable') {
            $source = $this->builder->jsonTables->table($first, $scope);
            $alias ??= throw $this->tree->error($first, 'JSON_TABLE is named, so that its columns are: JSON_TABLE(…) AS t.');
        } elseif ($first instanceof Node && $first->name === 'series') {
            $alias = $this->tree->unquote($this->tree->token($this->tree->first($first, 'rowsAlias'), 'name')->value);
            $source = $this->series($first, $alias, $scope);
        } elseif ($first instanceof Node && $first->name === 'rows') {
            $source = $this->rows($first, $scope);
            $named = $this->tree->first($first, 'rowsAlias', false);
            $alias = $named === null ? null : $this->tree->unquote($this->tree->token($named, 'name')->value);
        } elseif ($first instanceof Node && $first->name === 'joined') {
            // their names are seen outside, as those of any subquery
            $source = new Rows();
            $this->sources($first, new Scope($source, $scope), static fn (Source $s, ?BooleanType $on, JoinType $type) => $source->from($s, $on, $type));
        } elseif ($first instanceof Node && $first->name === 'subquery' && ($columns = $this->tree->first($first, 'columns', false)) !== null) {
            $this->tree->withoutList($this->tree->first($first, 'query'));
            $source = $this->builder->with->columnsNamed(
                $this->tree->first($first, 'query'),
                $this->tree->differentNames($this->tree->tokens($columns, 'name')),
                $scope,
            );
            $alias = $this->tree->unquote($this->tree->token($this->tree->first($first, 'rowsAlias'), 'name')->value);
        } elseif ($first instanceof Node && $first->name === 'inSchema') {
            $source = $this->tree->tableInSchema($first);
            $alias ??= $source->getName();
        } elseif ($first instanceof Node) {
            $this->tree->withoutList($this->tree->first($first, 'query'));
            $source = $this->builder->queries->query($this->tree->first($first, 'query'), $scope);
        } elseif ($first->name === 'object') {
            $source = $this->tree->object($first);

            if (!$source instanceof Source) {
                throw $this->tree->error($node, 'This object is not a source: a table, a query, a union or Values.');
            }

            $source = $source instanceof Table ? $this->builder->names->occurrence($source) : $source;
        } else {
            $name = $this->tree->unquote($first->value);
            $source = $this->builder->with->cte($name, $node)
                ?? (isset($this->builder->names->changed[$name]) ? $this->builder->names->occurrence($this->builder->names->changed[$name]) : new Table($name));
            $alias ??= $name;
        }

        if (($sample = $this->tree->first($node, 'sample', false)) !== null) {
            $source = $this->sampled($sample, $source, $scope);
        }

        if (!$scope->add($source, $alias)) {
            throw $this->tree->error($node, sprintf('Two sources named "%s" in one query: give one of them another name with AS.', $alias));
        }

        return $source;
    }

    /** (VALUES (1, 'a'), (2, 'b')) AS v (id, name): each database would name the columns its own way, so the names are said. */
    private function sampled(Node $node, Source $source, Scope $scope): Table
    {
        if (!$source instanceof Table) {
            throw $this->tree->error($node, 'TABLESAMPLE is of a table: of rows that are counted, WHERE RANDOM() < 0.1.');
        }

        $numbers = array_map(fn (Node $n): AbstractType => AbstractType::of($this->builder->expressions->expr($n, $scope)), $this->tree->nodes($node));

        try {
            return $this->builder->names->sampled($source, $source->sample($numbers[0], $numbers[1] ?? null, strtolower($this->tree->token($node, 'method')->value) === 'system'));
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** VALUES (1, 2), (3, 4) by itself: a query of its rows. */
    public function valuesQuery(Node $node, ?Scope $outer): Rows
    {
        $rows = $this->tree->all($node, 'row');
        $query = new Rows();
        $values = $this->rowsNamed($rows, array_map(static fn (int $i): string => 'column' . ($i + 1), array_keys($this->tree->nodes($rows[0]))), new Scope($query, $outer));

        $list = [];

        foreach ($values->columns as $name) {
            $list[$name] = AbstractType::of($this->builder->names->property($values, $name, $node));
        }

        return $query->from($values)->listed($list);
    }

    private function rows(Node $node, Scope $scope): Values
    {
        $columns = $this->tree->first($node, 'columns', false)
            ?? throw $this->tree->error($node, 'Name the columns of the rows: (VALUES (1, 2), (3, 4)) AS v (a, b).');
        $names = array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($columns, 'name'));

        if (count(array_unique(array_map(static fn (string $n): string => strtolower($n), $names))) !== count($names)) {
            throw $this->tree->error($columns, 'Two columns of the rows have one name.');
        }

        return $this->rowsNamed($this->tree->all($node, 'row'), $names, $scope);
    }

    /**
     * @param list<Node> $nodes
     * @param list<string> $names
     */
    private function rowsNamed(array $nodes, array $names, Scope $scope): Values
    {
        $rows = [];

        foreach ($nodes as $row) {
            $cells = $this->tree->nodes($row);

            if (count($cells) !== count($names)) {
                throw $this->tree->error($row, sprintf('%d values for %d columns.', count($cells), count($names)));
            }

            $rows[] = array_combine($names, array_map(
                fn (Node $cell): mixed => ChangeBuilder::cell(AbstractType::of($this->builder->expressions->expr($cell, $scope))),
                $cells,
            ));
        }

        return new Values(...$rows);
    }

    /**
     * GENERATE_SERIES(from, to[, step]) AS n: without a name for its column, it is called as the series, n.
     *
     * @return Series<DateTimeType>|Series<NumericType>
     */
    private function series(Node $node, string $alias, Scope $scope): Series
    {
        $parts = $this->tree->nodes($node);
        $step = in_array($parts[2]->name, ['rowsAlias', 'columns'], true) ? null : $parts[2];
        $ends = array_map(fn (Node $e): AbstractType => AbstractType::of($this->builder->expressions->expr($e, $scope)), array_slice($parts, 0, 2));
        $columns = $this->tree->first($node, 'columns', false);
        $name = $columns === null ? $alias : $this->tree->unquote($this->tree->token($columns, 'name')->value);

        try {
            if ($step?->name === 'interval') {
                $by = $this->builder->intervals->intervalValue($step, $scope);
                $number = $by->expression instanceof Literal && is_int($by->expression->value) ? $by->expression->value : throw $this->tree->error($step, 'The step of a series is known: an interval, not of a column.');
                $dates = array_map(static fn (AbstractType $e): DateTimeType => in_array($e->expression->sqlType(), [SqlType::DateTime, SqlType::Unknown], true) || $e->expression instanceof Literal && $e->expression->value === null ? new DateTimeType($e->expression) : throw new \InvalidArgumentException("A step by an INTERVAL is between dates: GENERATE_SERIES(DATE '2026-01-01', DATE '2026-01-31', INTERVAL '1' DAY)."), $ends);

                return Series::dates($dates[0], $dates[1], $by instanceof MonthsType ? Intervals::months($number) : Intervals::duration($number))->named($name);
            }

            $by = $step === null ? new Literal(1) : $this->builder->expressions->expr($step, $scope);

            if (!$by instanceof Literal || !is_int($by->value)) {
                throw $this->tree->error($step ?? $node, "The step of a series is a whole number, or of dates an interval: INTERVAL '1' DAY.");
            }

            $numbers = array_map(static fn (AbstractType $e): NumericType => match (true) {
                $e->expression->sqlType() === SqlType::DateTime => throw new \InvalidArgumentException("A series of dates says its step: GENERATE_SERIES(a, b, INTERVAL '1' DAY)."),
                $e->expression instanceof Literal && $e->expression->value === null, in_array($e->expression->sqlType(), [SqlType::Integer, SqlType::Unknown], true) => new NumericType($e->expression),
                default => throw new \InvalidArgumentException('A series is of whole numbers or of dates: of fractions — count from it, i * 0.5.'),
            }, $ends);

            return Series::numbers($numbers[0], $numbers[1], $by->value)->named($name);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /**
     * JSON_EACH(json) [WITH ORDINALITY] AS m (key, value[, n]): without names, the columns are key, value and ordinality.
     *
     * @return Unnest<JsonType>
     */
    private function members(Node $node, Scope $scope): Unnest
    {
        $members = Unnest::members(new JsonType($this->builder->json->json($node, $this->builder->expressions->expr($this->tree->nodes($node)[0], $scope))));
        $columns = $this->tree->first($node, 'columns', false);
        $names = $columns === null ? ['key', 'value', 'ordinality'] : $this->tree->differentNames($this->tree->tokens($columns, 'name'));
        $count = $node->get('ordinality') === null ? 2 : 3;

        if ($columns !== null && count($names) !== $count) {
            throw $this->tree->error($columns, sprintf('JSON_EACH%s names %d columns: the name of a member, its value%s.', $count === 3 ? ' WITH ORDINALITY' : '', $count, $count === 3 ? ', its number' : ''));
        }

        return $members->named([$names[1], $names[0], $names[2] ?? 'ordinality']);
    }

    /**
     * UNNEST(a, b) [WITH ORDINALITY] AS u(x, y[, n]): the arrays read in this scope, before the UNNEST;
     * without names the columns are value, value2… and ordinality; without WITH ORDINALITY, no number.
     */
    private function unnest(Node $node, Scope $scope): Unnest
    {
        $values = array_map(
            fn (Node $e): Expression => $this->builder->expressions->expr($e, $scope),
            array_values(array_filter($this->tree->nodes($node), static fn (Node $n): bool => !in_array($n->name, ['columns', 'unnestAlias'], true))),
        );

        // UNNEST(m) of a multirange: its ranges (docs/ranges.md)
        if (count($values) === 1 && $values[0]->sqlType() === SqlType::MultiRange) {
            $arrays = [$values[0]];
            $unnest = Unnest::ranges(new MultiRangeType($values[0]));
        } else {
            $arrays = array_map(fn (Expression $e): ArrayType => $this->builder->arrays->array($node, $e), $values);
            $unnest = Unnest::of(...$arrays);
        }
        $columns = $node->get('columns');

        if (!$columns instanceof Node) {
            $this->builder->names->spread($node, $unnest);

            return $unnest;
        }

        $names = array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($columns, 'name'));
        $ordinality = $node->get('ordinality') !== null;

        if (count($names) !== count($arrays) + ($ordinality ? 1 : 0)) {
            throw $this->tree->error($columns, sprintf('UNNEST of %d arrays%s names %d columns.', count($arrays), $ordinality ? ' WITH ORDINALITY' : '', count($arrays) + ($ordinality ? 1 : 0)));
        }

        try {
            return $unnest->named($ordinality ? $names : [...$names, 'ordinality']);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($columns, $e->getMessage());
        }
    }
}
