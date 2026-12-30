<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Into;
use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Expression\Returned;
use EugeneErg\Preparer\Expression\Function\UserCall;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Expression\SessionValue;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
use EugeneErg\Preparer\Expression\Aggregate\Count;
use EugeneErg\Preparer\Expression\DefaultValue;
use EugeneErg\Preparer\Expression\Excluded;
use EugeneErg\Preparer\Expression\Exists;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\FunctionCall;
use EugeneErg\Preparer\Expression\Function\In;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Expression\Function\Operator;
use EugeneErg\Preparer\Expression\Function\RowValue;
use EugeneErg\Preparer\Expression\Function\TextMatch;
use EugeneErg\Preparer\Expression\Function\TextQuery;
use EugeneErg\Preparer\Expression\Function\TextScore;
use EugeneErg\Preparer\Expression\Function\TextVector;
use EugeneErg\Preparer\Expression\Function\TypedValue;
use EugeneErg\Preparer\Expression\InQuery;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Old;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use LogicException;

/**
 * A value where it is used: whose it is, and how it gets there.
 *
 * @internal
 */
final class Placing
{
    /** The query whose aggregate is being written: values inside it are of each of its rows, not of a group. */
    private ?Node $counted = null;

    public function __construct(private readonly Unwinding $unwinding)
    {
    }

    public function at(Node $q, Expression $e): Plain\Value
    {
        return match (true) {
            $e instanceof Literal, $e instanceof Param, $e instanceof Argument, $e instanceof SessionValue, $e instanceof Returned, $e instanceof RawSql, $e instanceof DefaultValue => new Plain\Constant($e),
            $e instanceof Excluded => $e->table === $this->unwinding->upserted
                ? new Plain\Constant($e)
                : throw new PlacementException(PlacementError::SourceNotInQuery, sprintf('excluded() of "%s" is the row that was not inserted there: it is for onConflictUpdate() of that insert.', $e->table->getName())),
            $e instanceof Old => $this->old($q, $e),
            $e instanceof Field => $this->field($q, $e),
            $e instanceof Aggregate => $this->aggregate($q, $e),
            $e instanceof InQuery => $this->in($q, $e),
            $e instanceof \EugeneErg\Preparer\Expression\ArrayQuery, $e instanceof \EugeneErg\Preparer\Expression\ValueQuery => new Plain\Nested($e, $this->unwinding->queries->build(
                $this->unwinding->tree->find($q, $e->query) ?? throw new LogicException('A value of an unknown query.'),
            )),
            $e instanceof Exists => new Plain\Nested($e, $this->unwinding->queries->build(
                $this->unwinding->copies->onItsOwn($this->unwinding->tree->find($q, $e->query) ?? throw new LogicException('EXISTS of an unknown query.')),
                static fn (): array => [],
                true,
            )),
            $e instanceof UserCall => new Plain\Applied($e, $this->all($q, Into::arguments($e))),
            $e instanceof FunctionCall => $this->unwinding->computing->inside($q, $e) ?? new Plain\Applied($this->checked($e), $this->listed($e, $this->all($q, $e->arguments->toArray()))),
            $e instanceof WindowFunction => $this->window($q, $e),
            default => throw new LogicException('Unknown expression ' . $e::class),
        };
    }

    /**
     * x IN (a column of attached rows) would be IN of the one value they give, and fail where there are more.
     *
     * @param list<Plain\Value> $arguments
     * @return list<Plain\Value>
     */
    private function listed(FunctionCall $call, array $arguments): array
    {
        if ($call instanceof In && count($arguments) === 2 && $arguments[1] instanceof Plain\Nested && $arguments[1]->of instanceof Field) {
            throw new LogicException('in() takes values. Whether attached rows have one: $orders->some($o->user_id->equals($u->id)).');
        }

        return $arguments;
    }

    /** Mistakes of the user that are such in every database. */
    private function checked(FunctionCall $call): FunctionCall
    {
        $first = $call->arguments->getOrNull(0);

        if ($call instanceof Operator || $call instanceof In || $call instanceof Call && in_array($call->fn, [Func::Same, Func::Nullif], true)) {
            $this->checkDates($call);
        }

        if ($call instanceof TypedValue) {
            throw new LogicException('Column::…->value(…) is a value to write: it stands alone in set() of INSERT or UPDATE. In conditions the column says its type: $table->column(\'at\', Column::point()).');
        }

        if ($call instanceof TextVector || $call instanceof TextQuery) {
            throw new LogicException("to_tsvector('simple', text) and websearch_to_tsquery('simple', '…') go on the two sides of @@ (docs/search.md).");
        }

        // a tsvector: its words searched as they are, in the language it was made in (docs/search.md)
        if (($call instanceof TextMatch || $call instanceof TextScore) && $first?->sqlType() === SqlType::TextVector) {
            $made = $first instanceof Field ? $first->columnType()?->language : null;

            if ($call->arguments->count() > 1) {
                throw new LogicException('A text vector is searched alone: its words are already those of its columns (docs/search.md).');
            }

            if ($made !== null && $made !== $call->search->language) {
                throw new LogicException(sprintf('The text vector %s is made in \'%s\', the search is in \'%s\': it would miss word forms (docs/search.md).', $first->name, $made, $call->search->language));
            }

            if ($call instanceof TextScore && $call->measure === 'occurrences') {
                throw new LogicException('occurrences() counts words in the text: a text vector has no text (docs/search.md).');
            }
        }

        return $call;
    }

    /** A date of PHP next to a column of unknown type: with a zone it is a moment, without — the time on its clock. */
    private function checkDates(FunctionCall $call): void
    {
        $unknown = null;
        $date = false;

        foreach ($call->arguments->toArray() as $a) {
            $unknown = $a instanceof Field && $a->source instanceof Table && $a->type === SqlType::Unknown ? $a : $unknown;
            $date = $date || $a instanceof Literal && $a->instant !== null && !$a->moment;
        }

        if ($unknown !== null && $date) {
            throw Into::dateOfUnknown($unknown->name, 'compared with', "\$table->column('$unknown->name', Column::timestampTz()) or Column::timestamp()");
        }
    }

    /**
     * @param array<Expression> $all
     *
     * @return list<Plain\Value>
     */
    public function all(Node $q, array $all): array
    {
        return array_map(fn (Expression $e): Plain\Value => $this->at($q, $e), array_values($all));
    }

    /**
     * @param array<Order> $orders
     * @param bool $inSets of rows of grouping sets: a value outside its set is NULL
     *
     * @return list<Plain\Order>
     */
    public function orders(Node $q, array $orders, bool $inSets = false): array
    {
        return array_map(fn (Order $o): Plain\Order => new Plain\Order(
            $this->at($q, $o->value),
            $o->descending,
            $o->nulls(),
            $inSets && $o->value instanceof Field || $this->lacking($q, $o->value),
        ), array_values($orders));
    }

    /** A column, an aggregate or a value of a window whose row an outer join between it and $q may lack: NULL there, though it is never NULL itself. */
    private function lacking(Node $q, Expression $value): bool
    {
        $source = match (true) {
            $value instanceof Field => $value->source,
            $value instanceof Aggregate => $value->context,
            $value instanceof WindowFunction => $value->window->context,
            default => null,
        };

        for ($n = $source === null ? null : $this->unwinding->tree->find($q, $source); $n !== null && !$n->isAncestorOrSelfOf($q); $n = $n->parent) {
            if ($n->mayLack()) {
                return true;
            }
        }

        return false;
    }

    /** A column of a changed row as it was. */
    private function old(Node $q, Old $old): Plain\Value
    {
        [$table, $row] = $this->unwinding->old ?? [null, OldRow::None];

        if ($table === $old->table) {
            return match ($row) {
                OldRow::None => new Plain\Typed(new Plain\Constant(new Literal(null, $old->sqlType()))),
                OldRow::Read => $this->at($q, new Field($table, $old->column, $old->sqlType())),
                OldRow::Said => new Plain\Constant($old),
            };
        }

        // taken of the rows of a change in from()
        $changed = $this->unwinding->tree->find($q, $old->table)?->source;

        return $changed instanceof Changed
            ? $this->field($q, new Field($changed, $changed->change->take($old), $old->sqlType(), named: $old->type))
            : throw new PlacementException(PlacementError::SourceNotInQuery, sprintf('old() of "%s" is a row before its change: it is for what an INSERT, UPDATE or DELETE of that table returns.', $old->table->getName()));
    }

    private function field(Node $q, Field $field): Plain\Value
    {
        $node = $this->unwinding->tree->find($q, $field->source)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, sprintf('Field "%s" belongs to a source that is not in the query.', $field->name));
        // a column of a subquery by its name: inside the subquery it is what is selected so
        $selected = $node->isQuery() ? $node->query()->getSelect()[$field->name] ?? throw new PlacementException(
            PlacementError::SourceNotInQuery,
            sprintf('The query selects no "%s".', $field->name),
        ) : null;

        if ($selected !== null && $node->isAncestorOrSelfOf($q)) {
            return $this->at($node, $selected->expression);
        }

        $this->unwinding->entries->readColumn($field);
        $owner = $node->parent ?? throw new LogicException('A field of the root query.');

        if ($owner !== $q) {
            return $this->elsewhere($q, $owner, $field);
        }

        return match (true) {
            $selected !== null && $this->perRow($node) => $this->scalar($node, $selected->expression),
            // the one row of a Correlate query: joined for what is asked of it, not for its list
            $selected !== null && $node->joinType === JoinType::Correlate => $this->unwinding->lifting->ask($node, $selected->expression),
            $node->isUnion() => $this->unwinding->lifting->ofUnion($node, $field),
            $node->source instanceof Changed && !$node->source->named && $field->source !== $node->source => new Plain\Column($field, $node->place, $node->source->change->take($field), $field->columnType()),
            default => new Plain\Column($field, $node->place, $field->name, $field->columnType()),
        };
    }

    /** A value of $owner, used in $q: lifted up, or read from below (correlation). */
    private function elsewhere(Node $q, Node $owner, Field|WindowFunction $value): Plain\Value
    {
        $common = $q->isAncestorOrSelfOf($owner) ? $q : $this->unwinding->tree->commonAncestor($q, $owner);

        if ($common === $owner) {
            return $this->at($owner, $value); // a correlated reference to an outer query
        }

        return $this->from($this->unwinding->tree->childToward($common, $owner), $value);
    }

    private function from(Node $child, Field|WindowFunction|Aggregate $value): Plain\Value
    {
        return $this->perRow($child) ? $this->scalar($child, $value) : $this->unwinding->lifting->lift($child, $value);
    }

    /** A window function is computed in its query and taken from there like a column (docs/queries.md, §3). */
    private function window(Node $q, WindowFunction $function): Plain\Value
    {
        $home = $this->unwinding->tree->find($q, $function->window->context)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, 'A window of a query that is not in the tree.');

        if ($home === $q || $home === $q->originalOf) {
            $window = $function->window;

            return new Plain\Windowed(
                $function,
                $this->all($q, $function->arguments),
                $function->default === null ? null : $this->at($q, $function->default),
                $this->all($q, $window->partition),
                $this->orders($q, $window->order),
                $function->filter === null ? null : $this->at($q, $function->filter),
            );
        }

        if ($home->isAncestorOrSelfOf($q)) {
            throw new PlacementException(PlacementError::WindowInFilter, 'A window function is used inside a subquery of its own query.');
        }

        return $this->elsewhere($q, $home, $function);
    }

    private function aggregate(Node $q, Aggregate $aggregate): Plain\Value
    {
        $context = $this->unwinding->tree->find($q, $aggregate->context)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, 'An aggregate of a query that is not in the tree.');
        $context = $context->tally ?? $context;

        if ($context === $q || $context === $q->originalOf) {
            if ($this->counted === $q) {
                throw new PlacementException(PlacementError::AggregateInsideOwnContext, 'An aggregate of an aggregate of the same query, MAX(COUNT(*)). The groups are one query and what is counted of them another: $g = (new Rows())->from($orders)->groupBy($orders->user_id); $q = (new Rows())->from($g); $q->max($g->count()); in a string, SELECT MAX(g.count()) AS top FROM (FROM orders o GROUP BY o.user_id) g.');
            }

            return $this->aggregated($q, $aggregate);
        }

        if ($context->isAncestorOrSelfOf($q)) {
            throw new PlacementException(PlacementError::AggregateInsideOwnContext, 'An aggregate is used inside the query it counts.');
        }

        $parent = $context->parent ?? throw new LogicException('An aggregate of the root used outside it.');

        if ($parent !== $q) {
            $common = $q->isAncestorOrSelfOf($parent) ? $q : $this->unwinding->tree->commonAncestor($q, $parent);

            // One value per row of the context's parent: read from a query beside it, or lifted from there like a field (C18).
            return $common === $parent ? $this->at($parent, $aggregate) : $this->from($this->unwinding->tree->childToward($common, $parent), $aggregate);
        }

        if ($context->inline) {
            return $this->scalar($context, $aggregate);
        }

        // Beside groups it is of the group, as in HAVING: joined, it would have to be grouped by.
        if ($context->joinType === JoinType::Correlate && $this->ofGroup($q, $aggregate)) {
            return $this->scalar($context, $aggregate);
        }

        if ($context->joinType === JoinType::Correlate) {
            $context->groupedForParent = true;
            $column = $this->unwinding->lifting->ask($context, $aggregate, $this->at($context, $aggregate));

            return $aggregate instanceof Count ? new Plain\ZeroIfNull($column) : $column;
        }

        if (Walk::aggregates($context->query())) {
            // The query groups by itself: the aggregate is a column of each of its rows, lifted as one.
            return $this->unwinding->lifting->lift($context, $aggregate);
        }

        // Joined normally, it multiplies the rows: the value comes from a grouped copy of it (C9).
        $copy = $this->unwinding->copies->copyFor($q, $context);
        $column = $this->unwinding->lifting->ask($copy, $aggregate, $this->at($copy, $aggregate));

        // Joined outer, a parent row without matches gets no group: its count is 0, not NULL.
        return $aggregate instanceof Count && $copy->joinType !== JoinType::Inner ? new Plain\ZeroIfNull($column) : $column;
    }

    private function aggregated(Node $q, Aggregate $aggregate): Plain\Aggregated
    {
        [$before, $this->counted] = [$this->counted, $q];

        try {
            $filter = $aggregate->filter === null ? null : $this->at($q, $aggregate->filter);

            return new Plain\Aggregated(
                $aggregate,
                $aggregate->value === null ? null : $this->at($q, $aggregate->value),
                $filter,
                $this->orders($q, $aggregate->sorted()),
            );
        } finally {
            $this->counted = $before;
        }
    }

    /** An aggregate of an attached query, used in $q beside its groups: not in an aggregate of $q, not grouped by. */
    private function ofGroup(Node $q, Aggregate $aggregate): bool
    {
        if ($this->counted === $q || !Walk::aggregates($q->query())) {
            return false;
        }

        foreach (array_merge($q->query()->getGroupBy(), ...($q->query()->getGrouping()[1] ?? [])) as $key) {
            if (Walk::countsOf($key->expression, $aggregate->context)) {
                return false;
            }
        }

        return true;
    }

    /** value IN (SELECT one column …): the query's own single column. */
    private function in(Node $q, InQuery $in): Plain\Nested
    {
        $node = $this->unwinding->tree->find($q, $in->query) ?? throw new LogicException('IN of an unknown query.');
        $columns = $in->value instanceof RowValue ? $in->value->arguments->count() : 1;

        if (count($in->query->getSelect()) !== $columns) {
            throw new LogicException($columns === 1
                ? 'IN (subquery) needs a query that selects exactly one column.'
                : sprintf('A row of %d values is IN a query that selects as many columns, not %d.', $columns, count($in->query->getSelect())));
        }

        $value = $this->at($q, $in->value);

        return new Plain\Nested($in, $this->unwinding->queries->build($node), $value);
    }

    /** A value from a subquery inside the expression: (SELECT value FROM … WHERE …), one per row. */
    private function scalar(Node $child, Expression $value): Plain\Nested
    {
        if ($child->filter) {
            throw new PlacementException(PlacementError::ValueFromFilter, 'A value is taken from a subquery used only in EXISTS.');
        }

        $child = $this->unwinding->copies->onItsOwn($child);

        // More than one row is not guessed around: the database fails with "more than one row".
        $own = $value instanceof Aggregate && ($value->context === $child->source || ($child->children[0] ?? null)?->tally === $child && $value->context === $child->children[0]->source);

        return new Plain\Nested($value, $this->unwinding->queries->build($child, fn (): array => [$own ? $this->aggregated($child, $value) : self::typed($this->at($child, $value))], true));
    }

    /** Alone in a list a parameter is a text for PostgreSQL. */
    private static function typed(Plain\Value $value): Plain\Value
    {
        return $value instanceof Plain\Constant && !in_array($value->of->sqlType(), [SqlType::Unknown, SqlType::String], true) ? new Plain\Typed($value) : $value;
    }

    /**
     * Values of this child are taken as scalar subqueries: it is not in FROM, or it is Correlate without
     * limit: 1 — one value per row is then checked by the database ("more than one row"), not guessed (Р10).
     */
    private function perRow(Node $child): bool
    {
        return $child->inline
            || ($child->joinType === JoinType::Correlate && $child->isQuery() && !$child->query()->isOne());
    }
}
