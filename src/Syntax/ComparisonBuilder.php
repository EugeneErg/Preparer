<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\AllOf;
use EugeneErg\Preparer\Expression\Function\AnyOf;
use EugeneErg\Preparer\Expression\Function\Between;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\In;
use EugeneErg\Preparer\Expression\Function\IsNull;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;
use EugeneErg\Preparer\Expression\Function\Like;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\Function\RowOrder;
use EugeneErg\Preparer\Expression\Function\RowValue;
use EugeneErg\Preparer\Expression\InQuery;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\GeometryType;
use EugeneErg\Preparer\Type\InetType;
use EugeneErg\Preparer\Type\IntervalType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Type\MultiRangeType;
use EugeneErg\Preparer\Type\RangeType;

/**
 * =, <, IN, LIKE, BETWEEN, IS…: conditions of values and of rows.
 *
 * @internal
 */
final class ComparisonBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    /**
     * @param list<Node> $nodes
     * @return list<Expression>
     */
    public function each(array $nodes, Scope $scope): array
    {
        return array_map(fn (Node $n): Expression => $this->builder->expressions->expr($n, $scope), $nodes);
    }

    public function compare(Node $node, Scope $scope): Expression
    {
        $parts = $this->tree->nodes($node);
        $row = $this->tree->unwrap($parts[0]);

        if ($row->name === 'row' && count($node->children) > 1) {
            $overlaps = $this->tree->first($node, 'overlaps', false);

            return $overlaps === null ? $this->compareRow($node, $row, $scope) : $this->overlaps($row, $this->tree->nodes($overlaps)[0], $scope);
        }

        $left = $this->builder->expressions->expr($parts[0], $scope);

        if ($node->get('isNull') !== null) {
            return $node->get('isNot') !== null ? new Not(new IsNull($left)) : new IsNull($left);
        }

        if (($truth = $node->get('truth')) instanceof Token) {
            $truth = strtoupper($truth->value);

            if (!in_array($left->sqlType(), [SqlType::Boolean, SqlType::Unknown], true)) {
                throw $this->tree->error($node, sprintf('IS %s asks of a condition, and this is of type %s.', $truth, $left->sqlType()->value));
            }

            $is = $truth === 'UNKNOWN' ? new IsNull($left) : new Call(Func::Is, SqlType::Boolean, $truth, $left);

            return $node->get('isNot') !== null ? new Not($is) : $is;
        }

        if ($node->get('isDistinct') !== null) {
            [$left, $right] = $this->builder->expressions->numbers($node, $left, $this->builder->expressions->expr($parts[1], $scope));
            $same = AbstractType::of($left)->same(AbstractType::of($right))->expression;

            return $node->get('isNot') !== null ? $same : new Not($same);
        }

        if ($node->get('isJson') !== null) {
            $shape = $node->get('shape');
            $isJson = new Call(Func::IsJson, SqlType::Boolean, strtolower($shape instanceof Token ? $shape->value : 'value'), $left);

            return $node->get('isNot') !== null ? new Not($isJson) : $isJson;
        }

        foreach (['in', 'like', 'ilike', 'regexp', 'likeRegex', 'between'] as $name) {
            $predicate = $this->tree->first($node, $name, false);

            if ($predicate !== null) {
                $result = $this->predicate($predicate, $left, $scope);

                return $node->get('notOp') !== null ? new Not($result) : $result;
            }
        }

        $op = $node->get('op');

        if (!$op instanceof Token) {
            return $left;
        }

        $list = $this->builder->arrays->arrayOf($parts[1]);

        if ($list !== null) {
            // x = ANY (ARRAY[…]) is IN, x <> ALL (ARRAY[…]) NOT IN: how PostgreSQL writes them back
            $this->tree->canonical($node, 'x IN (…)');
            $quantifier = strtolower($this->tree->token($this->tree->unwrap($parts[1]), 'quantifier')->value);

            return match (true) {
                $op->value === '=' && $quantifier !== 'all' => $this->oneOf($node, $left, $this->each($list, $scope)),
                in_array($op->value, ['<>', '!='], true) && $quantifier === 'all' => new Not($this->oneOf($node, $left, $this->each($list, $scope))),
                default => throw $this->tree->error($node, 'ANY / ALL of a list: only = ANY (IN) and <> ALL (NOT IN).'),
            };
        }

        $quantified = $this->tree->unwrap($parts[1]);

        // x = ANY (a), x <> ALL (a): whether an array has x, as IN
        if ($quantified->name === 'quantified' && ($inner = $this->tree->nodes($quantified)[0] ?? null) !== null && $inner->name !== 'query') {
            $quantifier = strtolower($this->tree->token($quantified, 'quantifier')->value);
            $has = $this->builder->arrays->array($quantified, $this->builder->expressions->expr($inner, $scope))->has(AbstractType::of($left));

            return match (true) {
                $op->value === '=' && $quantifier !== 'all' => $has->expression,
                in_array($op->value, ['<>', '!='], true) && $quantifier === 'all' => new Not($has->expression),
                default => throw $this->tree->error($node, 'ANY / ALL of an array: = ANY (a) and <> ALL (a).'),
            };
        }

        return $this->comparison($node, $op->value, $left, $this->builder->expressions->expr($parts[1], $scope));
    }

    /** (start, end) OVERLAPS (start, end); an INTERVAL in place of an end is counted from its start. */
    private function overlaps(Node $left, Node $right, Scope $scope): Expression
    {
        $ends = [];

        foreach ([$left, $right] as $row) {
            [$start, $end] = $this->rowValues($row, $scope, 2);
            $isPeriod = in_array($end->sqlType(), [SqlType::Months, SqlType::Duration, SqlType::Interval], true);
            array_push($ends, $start, $isPeriod ? $this->builder->intervals->intervalArithmetic($row, $start, '+', $end) ?? $end : $end);
        }

        foreach ($ends as $end) {
            if (!in_array($end->sqlType(), [SqlType::DateTime, SqlType::Unknown], true)) {
                throw $this->tree->error($left, 'OVERLAPS is of periods of time: (start, end) OVERLAPS (start, end).');
            }
        }

        return new Call(Func::Overlaps, SqlType::Boolean, null, ...$ends);
    }

    /** @return list<Expression> the values of (a, b), as many as asked */
    private function rowValues(Node $node, Scope $scope, ?int $count = null): array
    {
        $row = $this->tree->unwrap($node);

        if ($row->name !== 'row' || $count !== null && count($this->tree->nodes($row)) !== $count) {
            throw $this->tree->error($node, sprintf('(a, b) is compared with as many values in brackets: %s here.', $count ?? 'two or more'));
        }

        if (($word = $row->get('rowWord')) instanceof Token) {
            $this->tree->canonical($word, '(a, b)');
        }

        return $this->each($this->tree->nodes($row), $scope);
    }

    /** (a, b) = (x, y), (a, b) > (x, y), (a, b) IN ((x, y), …), (a, b) IN (SELECT x, y …): docs/syntax.md */
    private function compareRow(Node $node, Node $row, Scope $scope): Expression
    {
        $left = $this->rowValues($row, $scope);
        $op = $node->get('op');
        $in = $this->tree->first($node, 'in', false);

        if ($node->get('isDistinct') !== null) {
            $same = new AllOf(...array_map(
                static fn (Expression $a, Expression $b): Expression => AbstractType::of($a)->same(AbstractType::of($b))->expression,
                $left,
                $this->rowValues($this->tree->nodes($node)[1], $scope, count($left)),
            ));

            return $node->get('isNot') !== null ? $same : new Not($same);
        }

        $pairs = fn (Node $other, string $by): array => array_map(
            fn (Expression $a, Expression $b): Expression => $this->comparison($node, $by, $a, $b),
            $left,
            $this->rowValues($other, $scope, count($left)),
        );

        if ($in !== null) {
            $query = $in->get('object') instanceof Token || $this->tree->first($in, 'query', false) !== null;
            $rows = $query ? [] : array_map(static fn (Node $other): Expression => new AllOf(...$pairs($other, '=')), $this->tree->nodes($in));
            $result = match (true) {
                $query => $this->in($in, new RowValue(...$left), $scope),
                count($rows) === 1 => $rows[0],
                default => new AnyOf(...$rows),
            };

            return $node->get('notOp') !== null ? new Not($result) : $result;
        }

        $by = $op instanceof Token ? $op->value : '';

        if ($by === '!=') {
            $this->tree->canonical($op, '<>');
        }

        $other = $this->tree->nodes($node)[1] ?? $node;

        try {
            return match ($by) {
                '=' => new AllOf(...$pairs($other, $by)),
                '<>', '!=' => new AnyOf(...$pairs($other, $by)),
                '<', '<=', '>', '>=' => RowOrder::of(...$pairs($other, $by)),
                default => throw $this->tree->error($node, '(a, b) has =, <>, <, <=, >, >= and IN.'),
            };
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    public function comparison(Node $node, string $op, Expression $left, Expression $right): Expression
    {
        // to_tsvector('simple', text) @@ websearch_to_tsquery('simple', '…'): full-text search (docs/search.md)
        if ($op === '@@') {
            if ($left instanceof \EugeneErg\Preparer\Expression\Function\TextVector && $right instanceof \EugeneErg\Preparer\Expression\Function\TextQuery
                && $left->language !== $right->search->language) {
                throw $this->tree->error($node, sprintf("@@ of text in '%s' and a search in '%s': one configuration on both sides (docs/search.md).", $left->language, $right->search->language));
            }

            return $left instanceof \EugeneErg\Preparer\Expression\Function\TextVector && $right instanceof \EugeneErg\Preparer\Expression\Function\TextQuery
                ? new \EugeneErg\Preparer\Expression\Function\TextMatch($right->search, ...$left->arguments->toArray())
                : throw $this->tree->error($node, "@@ is full-text search: to_tsvector('simple', text) @@ websearch_to_tsquery('simple', '…') (docs/search.md).");
        }

        if (in_array($op, ['=', '<>'], true) && $left->sqlType()->isFigure() && $right->sqlType()->isFigure()) {
            GeometryType::comparable($left, $right);
        }

        // figures: a point of a plane meets another as such, any other as a figure of the standard (docs/geometry.md)
        if (in_array($op, ['=', '<>'], true) && in_array(SqlType::Point, [$left->sqlType(), $right->sqlType()], true)) {
            [$left, $right] = GeometryType::unify($left, $right);
        }

        // a figure of a plane meets one of its type by = as such, any other figure as a figure of the standard
        if (in_array($op, ['=', '<>'], true) && $left->sqlType() !== $right->sqlType()
            && $left->sqlType()->isFigure() && $right->sqlType()->isFigure() && ($left->sqlType()->isPlaneFigure() || $right->sqlType()->isPlaneFigure())) {
            [$left, $right] = [GeometryType::asFigure($left), GeometryType::asFigure($right)];
        }

        // an address: << <<= >> >>= && and =, <>; text on the other side is an address (docs/inet.md)
        if ($left->sqlType() === SqlType::Inet || $right->sqlType() === SqlType::Inet) {
            return $this->inetCompare($node, $op, $left, $right);
        }

        // a multirange: @> an element, a range or a multirange; <@, && of either; = and <> (docs/ranges.md)
        if ($left->sqlType() === SqlType::MultiRange || $right->sqlType() === SqlType::MultiRange) {
            return $this->multirangeCompare($node, $op, $left, $right);
        }

        // a range: @> an element or a range, <@ a range, && a range (docs/ranges.md)
        if ($left->sqlType() === SqlType::Range || ($op === '<@' && $right->sqlType() === SqlType::Range)) {
            $range = new RangeType($left);

            if (!in_array($op, ['@>', '<@'], true) && $right->sqlType() !== SqlType::Range) {
                throw $this->tree->error($node, $op . ' takes ranges on both sides (docs/ranges.md).');
            }

            return match ($op) {
                '@>' => $range->contains(AbstractType::of($right))->expression,
                '<@' => $left->sqlType() === SqlType::Range ? $range->within(new RangeType($right))->expression : (new RangeType($right))->contains(AbstractType::of($left))->expression,
                '&&' => $range->overlaps(new RangeType($right))->expression,
                '<<' => $range->before(new RangeType($right))->expression,
                '>>' => $range->after(new RangeType($right))->expression,
                '-|-' => $range->adjacent(new RangeType($right))->expression,
                '&<' => $range->endsNotAfter(new RangeType($right))->expression,
                '&>' => $range->startsNotBefore(new RangeType($right))->expression,
                '=', '<>', '!=' => $op === '=' ? $range->equals(AbstractType::of($right))->expression : new Not($range->equals(AbstractType::of($right))->expression),
                default => throw $this->tree->error($node, "A range has @>, <@, &&, <<, >>, -|-, &<, &>, = and <>: '" . $op . "' is not one (docs/ranges.md)."),
            };
        }

        if ($op === '<@') {
            throw $this->tree->error($node, '<@ is of ranges: a <@ b of arrays and of JSON is b @> a.');
        }

        if (in_array($op, ['<<', '>>', '-|-', '&<', '&>'], true)) {
            throw $this->tree->error($node, $op . ' is of ranges (docs/ranges.md).');
        }

        if ($op === '@>' && $left->sqlType() === SqlType::Json) {
            return $right->sqlType() === SqlType::Json
                ? (new JsonType($left))->contains(new JsonType($right))->expression
                : throw $this->tree->error($node, "What JSON contains is JSON: data @> CAST('{\"a\": 1}' AS json), data @> JSON_OBJECT('a' VALUE t.b).");
        }

        if (in_array($op, ['@>', '&&'], true)) {
            $array = $this->builder->arrays->array($node, $left);
            $other = $this->builder->arrays->array($node, $right);

            return ($op === '@>' ? $array->contains($other) : $array->overlaps($other))->expression;
        }

        if ($left->sqlType() === SqlType::Array && in_array($op, ['=', '<>', '!='], true)) {
            $equals = $this->builder->arrays->array($node, $left)->equals(AbstractType::of($right));

            return $op === '=' ? $equals->expression : new Not($equals->expression);
        }

        if ($left->sqlType() === SqlType::Array && in_array($op, ['<', '<=', '>', '>='], true)) {
            $array = $this->builder->arrays->array($node, $left);
            $other = $this->builder->arrays->array($node, $right);

            try {
                return (match ($op) {
                    '<' => $array->less($other),
                    '<=' => $array->lessOrEquals($other),
                    '>' => $array->greater($other),
                    default => $array->greaterOrEquals($other),
                })->expression;
            } catch (\InvalidArgumentException $e) {
                throw $this->tree->error($node, $e->getMessage());
            }
        }

        if ($op === '!=') {
            $this->tree->canonical($node, '<>');
        }

        if ($op === '<=>') {
            throw $this->tree->error($node, 'Write a IS NOT DISTINCT FROM b (one spelling per operation: docs/syntax.md, C5).');
        }

        if (str_contains($op, '~')) {
            $this->tree->canonical($node, "x LIKE_REGEX 'pattern' [FLAG 'i'], or NOT (…)");
        }

        $mixed = $this->mixedComparison($op, $left, $right);

        if ($mixed !== null) {
            return $mixed;
        }

        if (!str_contains($op, '~')) {
            [$left, $right] = $this->builder->expressions->numbers($node, $left, $right);
        }

        return match ($op) {
            '~', '~*' => new Call(Func::RegexMatch, SqlType::Boolean, $op === '~' ? 'c' : 'i', $left, $right),
            '!~', '!~*' => new Not(new Call(Func::RegexMatch, SqlType::Boolean, $op === '!~' ? 'c' : 'i', $left, $right)),
            '=' => new Equals($left, $right),
            '<>', '!=' => new NotEquals($left, $right),
            '<' => new Less($left, $right),
            '<=' => new LessOrEquals($left, $right),
            '>' => new Greater($left, $right),
            default => new GreaterOrEquals($left, $right),
        };
    }

    /**
     * A comparison where months meet time (docs/intervals.md): equal by parts; greater or less when so after any
     * date, NULL when it depends on the date. Null when not such a comparison.
     */
    private function mixedComparison(string $op, Expression $left, Expression $right): ?Expression
    {
        $a = AbstractType::of($left);
        $b = AbstractType::of($right);

        if (!IntervalBuilder::isInterval($a) || !IntervalBuilder::isInterval($b) || ($a::class === $b::class && !$a instanceof IntervalType)) {
            return null;
        }

        $a = $a instanceof IntervalType ? $a : new IntervalType(IntervalType::code($a));

        return (match ($op) {
            '=' => $a->equals($b),
            '<>', '!=' => $a->notEquals($b),
            '<' => $a->less($b),
            '<=' => $a->lessOrEquals($b),
            '>' => $a->greater($b),
            '>=' => $a->greaterOrEquals($b),
            default => null,
        })?->expression;
    }

    private function predicate(Node $node, Expression $left, Scope $scope): Expression
    {
        $operands = $this->tree->nodes($node);

        return match ($node->name) {
            'like' => $this->like($node, $left, $scope),
            'ilike' => new Call(Func::Ilike, SqlType::Boolean, null, $left, $this->builder->expressions->expr($operands[0], $scope)),
            'regexp' => $this->tree->native ? new Call(Func::RegexMatch, SqlType::Boolean, 'c', $left, $this->builder->expressions->expr($operands[0], $scope))
                : throw $this->tree->error($node, "Write x LIKE_REGEX 'pattern' (one spelling per operation: docs/syntax.md, C5)."),
            'likeRegex' => new Call(
                Func::RegexMatch,
                SqlType::Boolean,
                $this->tree->caseFlag($node, ($flag = $this->tree->first($node, 'flag', false)) === null ? null : $this->builder->expressions->expr($this->tree->nodes($flag)[0], $scope)),
                $left,
                $this->builder->expressions->expr($operands[0], $scope),
            ),
            'between' => $this->between($node, $left, $this->builder->expressions->expr($operands[0], $scope), $this->builder->expressions->expr($operands[1], $scope), $node->get('symmetric') !== null),
            default => $this->in($node, $left, $scope),
        };
    }

    /** SYMMETRIC: the ends in either order, as the standard spells it out. */
    private function between(Node $node, Expression $value, Expression $from, Expression $to, bool $symmetric): Expression
    {
        [$value, $from] = $this->builder->expressions->numbers($node, $value, $from);
        [$value, $to] = $this->builder->expressions->numbers($node, $value, $to);

        return $symmetric ? new AnyOf(new Between($value, $from, $to), new Between($value, $to, $from)) : new Between($value, $from, $to);
    }

    private function like(Node $node, Expression $left, Scope $scope): Expression
    {
        $parts = $this->tree->nodes($node);
        $escape = isset($parts[1]) ? $this->builder->expressions->expr($parts[1], $scope) : null;

        if ($escape instanceof Literal && mb_strlen((string) $escape->value, 'UTF-8') !== 1) {
            throw $this->tree->error($node, 'ESCAPE is one character.');
        }

        return new Like($left, $this->builder->expressions->expr($parts[0], $scope), ...($escape === null ? [] : [$escape]));
    }

    private function in(Node $node, Expression $left, Scope $scope): Expression
    {
        if ($node->get('object') instanceof Token) {
            throw $this->tree->error($node, 'IN takes a list or a column of attached rows: CORRELATE {$query} o ON …, then x IN o.user_id.');
        }

        $query = $this->tree->first($node, 'query', false);

        if ($query !== null) {
            $this->tree->onlyInFrom($query, 'CORRELATE orders o ON …, then id IN o.user_id; for several values EXISTS (FROM orders o WHERE o.a = a AND o.b = b).');
            $this->builder->queries->namelessSelect = $this->tree->nodes($query)[0];

            return new InQuery($left, $this->builder->queries->asQuery($this->builder->queries->query($query, $scope)));
        }

        // x IN o.user_id: some of the rows has it. Written by us, so NULL is no trap of NOT IN: it is no match
        if (($rows = $this->tree->first($node, 'inRows', false)) !== null) {
            $column = $this->tree->first($rows, 'column');
            $names = $this->tree->tokens($column, 'name');
            $of = match (count($names)) {
                2 => $scope->rowsOf($this->builder->names->sourceNamed($column, $this->tree->unquote($names[0]->value), $scope)),
                3 => $this->builder->names->sourceInside($column, $this->tree->unquote($names[0]->value), $this->tree->unquote($names[1]->value), $scope)[1],
                default => null,
            };

            return $of !== null
                ? $of->some(new BooleanType(new Equals($this->builder->expressions->expr($column, $scope), $left)))->expression
                : throw $this->tree->error($node, 'IN takes a list or a column of a source attached by CORRELATE.');
        }

        $values = $this->tree->nodes($node);
        $given = count($values) === 1 ? $this->tree->listGiven($values[0]) : null;

        return match (true) {
            $given === [] => new Literal(false),
            $given !== null => $this->oneOf($node, $left, array_map(fn (mixed $value): Expression => $value !== null && (is_scalar($value) || $value instanceof \DateTimeInterface || $value instanceof \DateInterval || $value instanceof \BackedEnum)
                ? AbstractType::ofValue($value)->expression
                : throw $this->tree->error($node, sprintf('A list for IN is of numbers, texts, dates: %s is in it.', get_debug_type($value))), $given)),
            default => $this->oneOf($node, $left, $this->each($values, $scope)),
        };
    }

    /** @param list<Expression> $values */
    private function oneOf(Node $node, Expression $value, array $values): In
    {
        return new In($value, ...array_map(fn (Expression $v): Expression => $this->builder->expressions->numbers($node, $value, $v)[1], $values));
    }

    private function inetCompare(Node $node, string $op, Expression $left, Expression $right): Expression
    {
        $inet = fn (Expression $e): InetType => match (true) {
            $e->sqlType() === SqlType::Inet => new InetType($e),
            $e instanceof Literal && is_string($e->value) => InetType::value($e->value),
            default => throw $this->tree->error($node, $op . ' compares addresses: CAST(x AS inet) (docs/inet.md).'),
        };

        try {
            return match ($op) {
                '<<' => $inet($left)->within($inet($right))->expression,
                '<<=' => $inet($left)->withinOrEquals($inet($right))->expression,
                '>>' => $inet($left)->contains($inet($right))->expression,
                '>>=' => $inet($left)->containsOrEquals($inet($right))->expression,
                '&&' => $inet($left)->overlaps($inet($right))->expression,
                '=' => $inet($left)->equals($inet($right))->expression,
                '<>', '!=' => $inet($left)->notEquals($inet($right))->expression,
                default => throw $this->tree->error($node, "An address has <<, <<=, >>, >>=, &&, = and <>: '$op' is not one (docs/inet.md)."),
            };
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** A comparison with a multirange on a side: a range on the other is the multirange of it. */
    private function multirangeCompare(Node $node, string $op, Expression $left, Expression $right): Expression
    {
        $ranged = static fn (Expression $e): bool => in_array($e->sqlType(), [SqlType::Range, SqlType::MultiRange], true);
        $multi = fn (Expression $e): MultiRangeType => match ($e->sqlType()) {
            SqlType::MultiRange => new MultiRangeType($e),
            SqlType::Range => (new RangeType($e))->multi(),
            default => throw $this->tree->error($node, $op . ' takes ranges or multiranges on both sides (docs/ranges.md).'),
        };

        try {
            return match ($op) {
                '@>' => $ranged($right) ? $multi($left)->contains($multi($right))->expression : $multi($left)->contains(AbstractType::of($right))->expression,
                '<@' => $ranged($left) ? $multi($right)->contains($multi($left))->expression : $multi($right)->contains(AbstractType::of($left))->expression,
                '&&' => $multi($left)->overlaps($multi($right))->expression,
                '<<' => $multi($left)->before($multi($right))->expression,
                '>>' => $multi($left)->after($multi($right))->expression,
                '-|-' => $multi($left)->adjacent($multi($right))->expression,
                '&<' => $multi($left)->endsNotAfter($multi($right))->expression,
                '&>' => $multi($left)->startsNotBefore($multi($right))->expression,
                '=' => $multi($left)->equals($multi($right))->expression,
                '<>', '!=' => new Not($multi($left)->equals($multi($right))->expression),
                default => throw $this->tree->error($node, "A multirange has @>, <@, &&, <<, >>, -|-, &<, &>, = and <>: '$op' is not one (docs/ranges.md)."),
            };
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }
}
