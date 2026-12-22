<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
use EugeneErg\Preparer\Expression\Aggregate\Count;
use EugeneErg\Preparer\Expression\Aggregate\StringAgg;
use EugeneErg\Preparer\Expression\DefaultValue;
use EugeneErg\Preparer\Expression\Excluded;
use EugeneErg\Preparer\Expression\Exists;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Equals;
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
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\OnConflict;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;
use LogicException;

/**
 * Step 1, the same for every database: what the user wrote → an ordinary query (docs/placement.md, §5a). Knows no dialect.
 *
 * @internal
 */
final class Unwind
{
    /** @var array<int, Node> source id => node */
    private array $nodes = [];

    /** @var list<Node> */
    private array $occurrences = [];

    /** @var array<string, Node> */
    private array $copies = [];

    /** @var array<int, Node> */
    private array $ownReadings = [];

    /** @var array<int, true> */
    private array $aggregated = [];

    private int $aliasCounter = 0;

    private int $cteCounter = 0;

    /** @var array<int, array{entry: Plain\With, leader: ?Node, owner: ?self}> */
    private array $with = [];

    /** @var list<Plain\With> */
    private array $writing = [];

    /** @var array<int, Plain\With> */
    private array $recursiveSelf = [];

    private bool $recursive = false;

    /** @param Unwind|null $root the statement it is a part of */
    public function __construct(private readonly ?self $root = null)
    {
    }

    public function statement(Statement $statement): Plain\Statement
    {
        $body = match (true) {
            $statement instanceof SelectQuery => $this->build($this->tree($statement)),
            $statement instanceof InsertQuery => $this->insert($statement),
            $statement instanceof ModifyingQuery => $this->modify($statement),
            default => throw new LogicException('Unknown statement ' . $statement::class),
        };

        return new Plain\Statement($body, $this->entries(), $this->recursive, $this->aliasCounter, ResultColumns::of($statement));
    }

    /** An expression over one table, its columns bare: for CHECK, DEFAULT and indexes. */
    public function expression(Expression $expression, ?Table $table): Plain\Statement
    {
        $scope = $this->tree($table === null ? new SelectQuery() : (new SelectQuery())->from($table));

        foreach ($scope->children as $child) {
            $child->place = new Plain\Place();
        }

        return new Plain\Statement($this->at($scope, $expression), $this->entries(), $this->recursive, $this->aliasCounter, []);
    }

    /** @param list<Expression> $more what the statement reads besides its query: SET, RETURNING */
    private function tree(SelectQuery $root, array $more = []): Node
    {
        foreach ([...Walk::subtreeExpressions($root), ...$more] as $expression) {
            foreach (Walk::contexts($expression) as $context) {
                $this->aggregated[spl_object_id($context)] = true;
            }
        }

        $rootNode = new Node($root, null, null);
        $this->nodes[spl_object_id($root)] = $rootNode;

        if ($root->getOrigin() !== null) {
            $rootNode->occurrence = true;
            $rootNode->copyNodes[spl_object_id($root->getOrigin())] = $rootNode;
            $this->occurrences[] = $rootNode;
        }

        $this->buildChildren($rootNode, $rootNode->occurrence ? $rootNode : null);
        $this->planSharing($rootNode);

        return $rootNode;
    }

    private function nextAlias(): string
    {
        $root = $this->root ?? $this;

        return 't' . ++$root->aliasCounter;
    }

    // ---------------------------------------------------------------- WITH

    /** @param list<string> $columns */
    private function entry(int $id, ?string $name, array $columns, ?Node $leader = null): Plain\With
    {
        $root = $this->root ?? $this;

        if (!isset($root->with[$id])) {
            $name ??= 'w' . ++$root->cteCounter;

            foreach ($root->with as ['entry' => $entry]) {
                if ($entry->name === $name) {
                    throw new InvalidArgumentException(sprintf('Two different queries are named "%s" in WITH.', $name));
                }
            }

            $root->with[$id] = ['entry' => new Plain\With($name, $columns, $leader?->once), 'leader' => $leader, 'owner' => $leader === null ? null : $this];
        }

        return $this->read($root->with[$id]['entry']);
    }

    /** Read inside the body of another entry, it stands before that one. */
    private function read(Plain\With $entry): Plain\With
    {
        $writing = ($this->root ?? $this)->writing;
        $current = $writing[count($writing) - 1] ?? null;

        if ($current !== null && $current !== $entry) {
            $current->reads[spl_object_id($entry)] = $entry;
        }

        return $entry;
    }

    /**
     * A copy() with randomness has an entry of its own; while an entry is made, the step's reference to itself means
     * that entry.
     */
    private function recursive(Recursive $source): Plain\With
    {
        $root = $this->root ?? $this;
        $definition = $source->getDefinition();
        $definitionId = spl_object_id($definition);

        if (isset($root->recursiveSelf[$definitionId])) {
            return $this->read($root->recursiveSelf[$definitionId]);
        }

        $separate = $source->isSeparate()
            && (Repeat::differs($definition->query) || Repeat::differs($definition->step));
        $columns = array_map('strval', array_keys($definition->query->getSelect()));
        $entry = $this->entry($separate ? spl_object_id($source) : $definitionId, $separate ? null : $definition->name, $columns);
        $root->recursive = true;

        if ($entry->body === null) {
            $root->writing[] = $entry;
            $root->recursiveSelf[$definitionId] = $entry;

            try {
                $entry->distinct = $definition->distinct;
                $entry->body = $this->part($definition->query, $columns);
                $entry->step = $this->part($definition->step, $columns);
            } finally {
                unset($root->recursiveSelf[$definitionId]);
                array_pop($root->writing);
            }
        }

        return $entry;
    }

    /**
     * A query apart from this one, with these columns in this order; a bare value there is typed: the column has that
     * type in every row.
     *
     * @param list<string> $columns
     */
    private function part(SelectQuery $query, array $columns): Plain\Select
    {
        $child = new self($this->root ?? $this);
        $node = $child->tree($query);

        return $child->build($node, static function () use ($child, $node, $query, $columns): array {
            $list = [];

            foreach ($columns as $c) {
                $value = $child->at($node, $query->getSelect()[$c]->expression);
                $list[$c] = $value instanceof Plain\Constant ? new Plain\Typed($value) : $value;
            }

            return $list;
        });
    }

    /** @return list<Plain\With> */
    private function entries(): array
    {
        // Shared queries are made last: by now every value lifted out of them is known.
        do {
            $missing = false;

            foreach ($this->with as ['entry' => $entry, 'leader' => $leader, 'owner' => $owner]) {
                if ($entry->body === null && $leader !== null && $owner !== null) {
                    $missing = true;
                    $this->writing[] = $entry;
                    $entry->body = $owner->build($leader);
                    array_pop($this->writing);
                }
            }
        } while ($missing); // a body may read other shared queries

        // Each entry after the ones it reads; otherwise in order of first use.
        $ordered = [];

        while (count($ordered) < count($this->with)) {
            foreach ($this->with as ['entry' => $entry]) {
                if (!isset($ordered[spl_object_id($entry)]) && array_diff_key($entry->reads, $ordered) === []) {
                    $ordered[spl_object_id($entry)] = $entry;
                    continue 2;
                }
            }

            throw new PlacementException(PlacementError::DependencyCycle, 'Queries in WITH read each other.');
        }

        return array_values($ordered);
    }

    // ---------------------------------------------------------------- a value where it is used

    private function at(Node $q, Expression $e): Plain\Value
    {
        return match (true) {
            $e instanceof Literal, $e instanceof Param, $e instanceof RawSql, $e instanceof DefaultValue, $e instanceof Excluded => new Plain\Constant($e),
            $e instanceof Field => $this->field($q, $e),
            $e instanceof Aggregate => $this->aggregate($q, $e),
            $e instanceof InQuery => $this->in($q, $e),
            $e instanceof \EugeneErg\Preparer\Expression\ArrayQuery, $e instanceof \EugeneErg\Preparer\Expression\ValueQuery => new Plain\Nested($e, $this->build(
                $this->find($q, $e->query) ?? throw new LogicException('A value of an unknown query.'),
            )),
            $e instanceof Exists => new Plain\Nested($e, $this->build(
                $this->onItsOwn($this->find($q, $e->query) ?? throw new LogicException('EXISTS of an unknown query.')),
                static fn (): array => [],
                true,
            )),
            $e instanceof FunctionCall => new Plain\Applied($this->checked($e), $this->all($q, $e->arguments->toArray())),
            $e instanceof WindowFunction => $this->window($q, $e),
            default => throw new LogicException('Unknown expression ' . $e::class),
        };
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
    private function all(Node $q, array $all): array
    {
        return array_map(fn (Expression $e): Plain\Value => $this->at($q, $e), array_values($all));
    }

    /**
     * @param array<Order> $orders
     *
     * @return list<Plain\Order>
     */
    private function orders(Node $q, array $orders): array
    {
        return array_map(fn (Order $o): Plain\Order => new Plain\Order($this->at($q, $o->value), $o->descending, $o->nulls()), array_values($orders));
    }

    private function field(Node $q, Field $field): Plain\Value
    {
        $node = $this->find($q, $field->source)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, sprintf('Field "%s" belongs to a source that is not in the query.', $field->name));
        // a column of a subquery by its name: inside the subquery it is what is selected so
        $selected = $node->isQuery() ? $node->query()->getSelect()[$field->name] ?? throw new PlacementException(
            PlacementError::SourceNotInQuery,
            sprintf('The query selects no "%s".', $field->name),
        ) : null;

        if ($selected !== null && $node->isAncestorOrSelfOf($q)) {
            return $this->at($node, $selected->expression);
        }

        $owner = $node->parent ?? throw new LogicException('A field of the root query.');

        if ($owner !== $q) {
            return $this->elsewhere($q, $owner, $field);
        }

        return match (true) {
            $selected !== null && $this->perRow($node) => $this->scalar($node, $selected->expression),
            // the one row of a Correlate query: joined for what is asked of it, not for its list
            $selected !== null && $node->joinType === JoinType::Correlate => $this->ask($node, $selected->expression),
            $node->isUnion() => $this->ofUnion($node, $field),
            default => new Plain\Column($field, $node->place, $field->name, $field->columnType()),
        };
    }

    /** A value of $owner, used in $q: lifted up, or read from below (correlation). */
    private function elsewhere(Node $q, Node $owner, Field|WindowFunction $value): Plain\Value
    {
        $common = $q->isAncestorOrSelfOf($owner) ? $q : $this->commonAncestor($q, $owner);

        if ($common === $owner) {
            return $this->at($owner, $value); // a correlated reference to an outer query
        }

        return $this->from($this->childToward($common, $owner), $value);
    }

    private function from(Node $child, Field|WindowFunction|Aggregate $value): Plain\Value
    {
        return $this->perRow($child) ? $this->scalar($child, $value) : $this->lift($child, $value);
    }

    /** A window function is computed in its query and taken from there like a column (docs/queries.md, §3). */
    private function window(Node $q, WindowFunction $function): Plain\Value
    {
        $home = $this->find($q, $function->window->context)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, 'A window of a query that is not in the tree.');

        if ($home === $q || $home === $q->originalOf) {
            $window = $function->window;

            return new Plain\Windowed(
                $function,
                $this->all($q, $function->arguments),
                $function->default === null ? null : $this->at($q, $function->default),
                $this->all($q, $window->partition),
                $this->orders($q, $window->order),
            );
        }

        if ($home->isAncestorOrSelfOf($q)) {
            throw new PlacementException(PlacementError::WindowInFilter, 'A window function is used inside a subquery of its own query.');
        }

        return $this->elsewhere($q, $home, $function);
    }

    private function aggregate(Node $q, Aggregate $aggregate): Plain\Value
    {
        $context = $this->find($q, $aggregate->context)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, 'An aggregate of a query that is not in the tree.');
        $context = $context->tally ?? $context;

        if ($context === $q || $context === $q->originalOf) {
            return $this->aggregated($q, $aggregate);
        }

        if ($context->isAncestorOrSelfOf($q)) {
            throw new PlacementException(PlacementError::AggregateInsideOwnContext, 'An aggregate is used inside the query it counts.');
        }

        $parent = $context->parent ?? throw new LogicException('An aggregate of the root used outside it.');

        if ($parent !== $q) {
            if (!$q->isAncestorOrSelfOf($parent)) {
                throw new LogicException('Not supported yet: an aggregate of a query from another branch.');
            }

            // One value per row of the context's parent, lifted from there like a field (C18).
            return $this->from($this->childToward($q, $parent), $aggregate);
        }

        if ($context->inline) {
            return $this->scalar($context, $aggregate);
        }

        if ($context->joinType === JoinType::Correlate) {
            $context->groupedForParent = true;
            $column = $this->ask($context, $aggregate, $this->at($context, $aggregate));

            return $aggregate instanceof Count ? new Plain\ZeroIfNull($column) : $column;
        }

        if (Walk::aggregates($context->query())) {
            // The query groups by itself: the aggregate is a column of each of its rows, lifted as one.
            return $this->lift($context, $aggregate);
        }

        // Joined normally, it multiplies the rows: the value comes from a grouped copy of it (C9).
        $copy = $this->copyFor($q, $context);
        $column = $this->ask($copy, $aggregate, $this->at($copy, $aggregate));

        // Joined outer, a parent row without matches gets no group: its count is 0, not NULL.
        return $aggregate instanceof Count && $copy->joinType !== JoinType::Inner ? new Plain\ZeroIfNull($column) : $column;
    }

    private function aggregated(Node $q, Aggregate $aggregate): Plain\Aggregated
    {
        $filter = $aggregate->filter === null ? null : $this->at($q, $aggregate->filter);

        return new Plain\Aggregated(
            $aggregate,
            $aggregate->value === null ? null : $this->at($q, $aggregate->value),
            $filter,
            $this->orders($q, $aggregate instanceof \EugeneErg\Preparer\Expression\Aggregate\ArrayAgg || $aggregate instanceof StringAgg ? $aggregate->order : []),
        );
    }

    /** value IN (SELECT one column …): the query's own single column. */
    private function in(Node $q, InQuery $in): Plain\Nested
    {
        $node = $this->find($q, $in->query) ?? throw new LogicException('IN of an unknown query.');
        $columns = $in->value instanceof RowValue ? $in->value->arguments->count() : 1;

        if (count($in->query->getSelect()) !== $columns) {
            throw new LogicException($columns === 1
                ? 'IN (subquery) needs a query that selects exactly one column.'
                : sprintf('A row of %d values is IN a query that selects as many columns, not %d.', $columns, count($in->query->getSelect())));
        }

        $value = $this->at($q, $in->value);

        return new Plain\Nested($in, $this->build($node), $value);
    }

    /** A value from a subquery inside the expression: (SELECT value FROM … WHERE …), one per row. */
    private function scalar(Node $child, Expression $value): Plain\Nested
    {
        if ($child->filter) {
            throw new PlacementException(PlacementError::ValueFromFilter, 'A value is taken from a subquery used only in EXISTS.');
        }

        $child = $this->onItsOwn($child);

        // More than one row is not guessed around: the database fails with "more than one row".
        $own = $value instanceof Aggregate && ($value->context === $child->source || ($child->children[0] ?? null)?->tally === $child && $value->context === $child->children[0]->source);

        return new Plain\Nested($value, $this->build($child, fn (): array => [$own ? $this->aggregated($child, $value) : $this->at($child, $value)], true));
    }

    /** The column under which $child gives a value to its parent, lifting it if needed (П2). */
    private function lift(Node $child, Field|Aggregate|WindowFunction $value): Plain\Column
    {
        $query = $child->query();
        $what = match (true) {
            $value instanceof Field => sprintf('Field "%s"', $value->name),
            $value instanceof Aggregate => 'An aggregate',
            default => 'A window function',
        };

        if ($query->distinct && $this->userAlias($query, $value) === null) {
            throw new PlacementException(PlacementError::LiftThroughDistinctOrGroup, $what . ' is lifted through DISTINCT.');
        }

        if (Walk::aggregates($query) && !$this->isGrouped($child, $value)) {
            throw new PlacementException(PlacementError::LiftThroughDistinctOrGroup, $what . ' is lifted through GROUP BY.');
        }

        return $this->ask($child, $value);
    }

    private function ask(Node $child, Expression $expression, ?Plain\Value $value = null): Plain\Column
    {
        // the WITH body gives it to every reader
        return new Plain\Column($expression, $child->place, $this->give($child->sharedWith ?? $child, $expression, $value));
    }

    /** The name under which $child gives the value: the one in its list, or a new one. */
    private function give(Node $child, Expression $expression, ?Plain\Value $value): string
    {
        // A grouped copy for an aggregate has no select list of its own to reuse.
        $alias = $this->onlyAsked($child) ? null : $this->userAlias($child->query(), $expression, $child);

        if ($alias !== null) {
            $child->read = true;

            return $alias;
        }

        // A column reached two ways (a source and its handle from of()) is one column.
        $node = $expression instanceof Field ? $this->find($child, $expression->source) : null;
        $identity = $node === null
            ? (string) $expression->identity()
            : 'column#' . spl_object_id($node) . '.' . $expression->name . '@' . ($expression->part ?? '');

        if (!isset($child->columns[$identity])) {
            $value ??= $this->at($child, $expression);
            $child->columns[$identity] = ['c' . ++$child->columnCounter, $value];
        }

        return $child->columns[$identity][0];
    }

    private function ofUnion(Node $union, Field $field): Plain\Value
    {
        /** @var Union $source */
        $source = $union->source;
        $column = new Plain\Column($field, $union->place, $field->name);

        if ($source->getOperator() !== SetOperator::Union) {
            return $column; // every column is there; Union::field() checked the name
        }

        $selectedBy = array_keys(array_filter(
            $source->parts,
            static fn (SelectQuery $part): bool => isset($part->getSelect()[$field->name]),
        ));

        if ($field->part === null ? $selectedBy === [] : !in_array($field->part - 1, $selectedBy, true)) {
            throw new PlacementException(PlacementError::NoSuchUnionColumn, sprintf('Column "%s".', $field->name));
        }

        if ($source->distinct && ($field->part !== null || count($selectedBy) !== count($source->parts))) {
            throw new PlacementException(PlacementError::AutoColumnInDistinctUnion, sprintf('Column "%s".', $field->name));
        }

        $union->unionColumns[$field->name] ??= $field->type;

        if ($field->part === null) {
            return $column;
        }

        $union->unionKey = true;

        return new Plain\OfPart($field, $column, $field->part);
    }

    // ---------------------------------------------------------------- INSERT / UPDATE / DELETE

    private function insert(InsertQuery $insert): Plain\Insert
    {
        $into = $insert->into;
        $set = $insert->getSet();
        $rows = $this->valuesRows($insert);
        $source = $insert->source;
        $selectsItself = $set === [] && $source instanceof SelectQuery && $source->getSelect() !== [];
        $names = array_map('strval', match (true) {
            $selectsItself => array_keys($source->getSelect()),
            $set === [] && $source instanceof Values => $source->columns,
            default => array_keys($set),
        });

        if ($source === null) {
            $rows = [self::expressions($set)];
        }

        if ($rows !== null) {
            $scope = $this->tree(self::withSubqueries(new SelectQuery(), array_merge(...$rows)));
            $body = array_map(fn (array $row): array => array_map(
                fn (string $column, Expression $value): Plain\Value => $this->at($scope, Into::into($into, $column, $value)),
                $names,
                $row,
            ), $rows);
        } elseif ($selectsItself) {
            // INSERT INTO t (cols) SELECT …: the query's own select list, named after the columns.
            $body = $this->build($this->tree($source));
        } else {
            $list = [];

            foreach ($set as $column => $value) {
                $list[$column] = AbstractType::of(Into::into($into, (string) $column, $value->expression));
            }

            $body = $this->build($this->tree((new SelectQuery())->from($source ?? throw new LogicException('An insert without rows.'))->select($list)));
        }

        $returning = [];

        foreach ($insert->getReturning() as $alias => $value) {
            $field = $value->expression;

            if (!$field instanceof Field || $field->source !== $into) {
                throw new PlacementException(PlacementError::SourceNotInQuery, 'INSERT … RETURNING takes columns of the inserted table only.');
            }

            $returning[$alias] = new Plain\Column($field, new Plain\Place(), $field->name);
        }

        return new Plain\Insert($into, $names, $body, $insert->getOnConflict() === null ? null : $this->conflict($into, $insert->getOnConflict()), $returning);
    }

    private function conflict(Table $into, OnConflict $conflict): Plain\Conflict
    {
        $child = new self($this->root ?? $this);
        $scope = $child->tree(self::withSubqueries((new SelectQuery())->from($into), self::expressions($conflict->set ?? [])));
        $place = $scope->children[0]->place = new Plain\Place(null, $into);

        return new Plain\Conflict(
            $conflict->columns,
            $place,
            $conflict->set === null ? null : $child->assignments($scope, $into, $conflict->set),
            $conflict->where === null ? null : $child->at($scope, $conflict->where->expression),
        );
    }

    /**
     * @param array<string, AbstractType> $set
     *
     * @return array<string, Plain\Value>
     */
    private function assignments(Node $scope, Table $target, array $set): array
    {
        $values = [];

        foreach ($set as $column => $value) {
            $values[$column] = $this->at($scope, Into::into($target, (string) $column, $value->expression));
        }

        return $values;
    }

    /**
     * UPDATE / DELETE through the same placement as SELECT (docs/placement.md, §8). The target is the
     * first source of a query. An Inner source whose values are used (set, returning) becomes a scalar
     * subquery per target row — the database itself fails if there is more than one candidate — plus
     * EXISTS on it, so that rows without a match stay untouched, as with a join. Inner sources only
     * filtered on become one EXISTS (…). Correlate sources are scalar subqueries.
     */
    private function modify(ModifyingQuery $statement): Plain\Modify
    {
        $set = $statement instanceof UpdateQuery ? $statement->getSet() : null;
        $read = [...self::expressions($set ?? []), ...self::expressions($statement->getReturning())];
        $used = [];

        foreach (array_merge([], ...array_map(static fn (Expression $e): array => Walk::sources($e), $read)) as $source) {
            $used[spl_object_id($source)] = true;
        }

        $root = (new SelectQuery())->from($statement->target);
        $filter = new SelectQuery();
        /** @var array<int, SelectQuery> $owners source id => the query its conditions go to */
        $owners = [];

        foreach ($statement->getJoins() as $join) {
            $on = $join->on === null ? null : new BooleanType($join->on);
            $sources = Walk::subtreeSources($join->source);
            $isValue = array_filter($sources, static fn (Source $s): bool => isset($used[spl_object_id($s)])) !== [];

            if ($join->type === JoinType::Inner && $isValue) {
                $owner = (new SelectQuery())->from($join->source, $on);
                $root->from($owner, joinType: JoinType::Correlate)->where($owner->exists());
            } elseif ($join->type === JoinType::Correlate) {
                $owner = $root;
                $root->from($join->source, $on, JoinType::Correlate);
            } elseif ($join->type === JoinType::Inner) {
                $owner = $filter;
                $filter->from($join->source, $on);
            } else {
                throw new PlacementException(PlacementError::JoinTypeNotSupported, sprintf('%s JOIN in UPDATE/DELETE.', strtoupper($join->type->value)));
            }

            foreach ($sources as $source) {
                $owners[spl_object_id($source)] = $owner;
            }
        }

        // A condition goes where its sources are: the filter wins, then a value source, then the target.
        foreach ($statement->getWhere() as $condition) {
            $targets = array_map(
                static fn (Source $s): ?SelectQuery => $owners[spl_object_id($s)] ?? null,
                Walk::sources($condition->expression),
            );
            $owner = in_array($filter, $targets, true) ? $filter : (array_values(array_filter($targets))[0] ?? $root);
            $owner->where($condition);
        }

        if ($filter->getJoins() !== []) {
            $root->where($filter->exists());
        }

        $scope = $this->tree(self::withSubqueries($root, self::expressions($set ?? [])), $read);

        foreach ($scope->children as $child) {
            if ($child->joinType === JoinType::Correlate) {
                $child->inline = true; // one value per target row: a scalar subquery
            }
        }

        $set = $set === null ? null : $this->assignments($scope, $statement->target, $set);
        $returning = array_map(fn (AbstractType $v): Plain\Value => $this->at($scope, $v->expression), $statement->getReturning());

        return new Plain\Modify($statement->target, $scope->children[0]->place, $set, $this->build($scope, static fn (): array => [], true)->where, $returning);
    }

    /**
     * @param array<AbstractType> $values
     *
     * @return list<Expression>
     */
    private static function expressions(array $values): array
    {
        return array_map(static fn (AbstractType $v): Expression => $v->expression, array_values($values));
    }

    /**
     * The rows of an insert from Values, cell by cell in the order of the inserted columns — when each
     * value is a column of those Values or reads nothing; null otherwise (INSERT … SELECT then).
     *
     * @return list<list<Expression>>|null
     */
    private function valuesRows(InsertQuery $insert): ?array
    {
        $values = $insert->source;

        if (!$values instanceof Values) {
            return null;
        }

        $set = $insert->getSet() !== [] ? $insert->getSet() : array_combine(
            $values->columns,
            array_map(static fn (string $c): AbstractType => AbstractType::of(new Field($values, $c, SqlType::Unknown)), $values->columns),
        );

        foreach ($set as $value) {
            $expression = $value->expression;

            if (!($expression instanceof Field && $expression->source === $values) && Walk::sources($expression) !== []) {
                return null;
            }
        }

        return array_map(static fn (array $row): array => array_values(array_map(
            static function (AbstractType $value) use ($row, $values): Expression {
                $expression = $value->expression;

                if (!$expression instanceof Field || $expression->source !== $values) {
                    return $expression;
                }

                $cell = $row[$expression->name];

                return $cell instanceof AbstractType ? $cell->expression : new Literal($cell);
            },
            $set,
        )), $values->rows);
    }

    /**
     * The subqueries of values written outside the query itself (VALUES, SET) get their nodes as those of its select list.
     *
     * @param array<Expression> $values
     */
    private static function withSubqueries(SelectQuery $query, array $values): SelectQuery
    {
        $select = [];

        foreach (array_values($values) as $i => $value) {
            if (Walk::subqueries($value) !== []) {
                $select['v' . $i] = AbstractType::of($value);
            }
        }

        return $query->select($select);
    }


    // ---------------------------------------------------------------- a query

    /**
     * @param (\Closure(): array<Plain\Value>)|null $values the list to use instead of the query's own
     */
    private function build(Node $q, ?\Closure $values = null, bool $bare = false): Plain\Select
    {
        $query = $q->query();
        $plain = new Plain\Select();
        $plain->bare = $bare;
        $plain->grouped = Walk::aggregates($query) || $q->groupedForParent;

        // 1. select
        if ($values !== null) {
            $plain->list = $values();
        } elseif (!$this->onlyAsked($q)) {
            foreach ($query->getSelect() as $alias => $value) {
                if ($plain->grouped && !$q->groupedForParent && !$this->isGrouped($q, $value->expression)) {
                    throw new PlacementException(PlacementError::UngroupedNextToAggregate, sprintf('Column "%s".', $alias));
                }

                $plain->list[$alias] = $this->at($q, $value->expression);
            }
        }

        // 2. from: order, attach, ask for the keys
        foreach ($q->children as $child) {
            if ($child->joinType === JoinType::Correlate && $child->columns === [] && !$child->read && !$child->groupedForParent) {
                $child->inline = true; // only scalar values were taken from it: no join needed
            }
        }

        $children = $this->order($q);
        $on = [];

        foreach ($children as $i => $child) {
            if ($i > 0) {
                $this->classify($child);

                if ($child->onKeys !== []) {
                    if ($child->kind === PlacementKind::Lateral) {
                        throw new PlacementException(PlacementError::LiftThroughDistinctOrGroup, 'An aggregate of a subquery that is both joined on keys and read per row.');
                    }

                    $child->kind = PlacementKind::Decorrelated;
                    $child->keys = [...$child->keys, ...$child->onKeys];
                }

                $on[$i] = $this->on($q, $child);
            }
        }

        // 3. where / having
        // The ON of whatever stands first in FROM is a WHERE condition; the others stay in their JOIN.
        $conditions = isset($children[0]) && $children[0]->on !== null ? Walk::conjuncts($children[0]->on) : [];

        foreach ($query->getWhere() as $condition) {
            array_push($conditions, ...Walk::conjuncts($condition->expression));
        }

        array_push($conditions, ...($q->within === null ? [] : Walk::conjuncts($q->within)));

        $values = static fn (array $all): array => array_map(static fn ($v): Expression => $v->expression, $all);

        foreach ([...$conditions, ...$values($query->getGroupBy()), ...$values($query->getHaving())] as $expression) {
            if (Walk::windowsOf($expression, $query)) {
                throw new PlacementException(PlacementError::WindowInFilter, 'A window function of this query in its own WHERE, ON, GROUP BY or HAVING.');
            }
        }

        foreach ($conditions as $condition) {
            if (isset($q->consumed[(string) $condition->identity()])) {
                continue;
            }

            if (Walk::countsOf($condition, $query)) {
                $plain->having[] = $this->at($q, $condition);
            } else {
                $plain->where[] = $this->at($q, $condition);
            }
        }

        // 4. group by
        $plain->groupBy = $this->all($q, $values($query->getGroupBy()));
        $grouping = $query->getGrouping();
        $plain->grouping = $grouping === null ? null : [$grouping[0], array_map(fn (array $set): array => $this->all($q, $values($set)), $grouping[1])];

        if ($q->groupedForParent || $q->joinType === JoinType::Correlate && $q->kind === PlacementKind::Decorrelated) {
            $plain->keys = $this->all($q, array_column($q->keys, 0));
        }

        // 5. having, order by
        array_push($plain->having, ...$this->all($q, $values($query->getHaving())));
        // grouped by its keys, its rows have no order of their own
        $plain->orderBy = $this->onlyAsked($q) ? [] : $this->orders($q, $query->getOrderBy());
        $plain->distinctOn = $this->all($q, $values($query->getDistinctOn()));
        $plain->first = $query->getDistinctOn() === [] ? [] : $this->orders($q, $query->orderOfFirst());
        [$plain->distinct, $plain->limit, $plain->offset] = [$query->distinct, $query->limit, $query->offset];

        if ($query->getLock() !== null && !$bare) {
            [$mode, $wait, $of] = $query->getLock();
            $plain->lock = [$mode, $wait, array_map(function (Source $source) use ($q): Plain\Place {
                $node = $this->find($q, $source);

                return $node !== null && $node->parent === $q
                    ? $node->place
                    : throw new PlacementException(PlacementError::SourceNotInQuery, 'FOR … OF takes sources of the locking query\'s own from().');
            }, $of)];
        }

        // 6. subqueries: dependents first, so they can still ask their providers for values
        foreach (array_reverse($children, true) as $i => $child) {
            $source = $this->source($child);
            array_unshift($plain->from, new Plain\Join($child->place, $source, $child->joinType, $child->kind === PlacementKind::Lateral, $on[$i] ?? []));
        }

        // 7. what was asked of it is known now
        if (!$bare) {
            foreach ($q->columns as [$alias, $value]) {
                $plain->list[$alias] = $value;
            }
        }

        return $plain;
    }

    /** @return list<Plain\Value> what joins $child */
    private function on(Node $q, Node $child): array
    {
        $on = $child->on === null ? [] : [$this->at($q, $child->on)];

        foreach ($child->kind === PlacementKind::Decorrelated ? $child->keys : [] as [$inner, $outer, $innerLeft]) {
            $key = $this->ask($child, $inner);
            $other = $this->at($q, $outer);
            $on[] = new Plain\Applied(new Equals($inner, $outer), $innerLeft ? [$key, $other] : [$other, $key]);
        }

        return $on;
    }

    private function source(Node $node): Table|View|Plain\Select|Plain\Union|Plain\With|Plain\Rows|Plain\Unnest
    {
        $source = $node->source;

        return match (true) {
            $source instanceof Table, $source instanceof View => $source,
            $source instanceof \EugeneErg\Preparer\Source\Unnest => new Plain\Unnest(
                $source,
                $this->all($node->parent ?? throw new LogicException('UNNEST at the root.'), $source->arrays),
            ),
            $source instanceof Recursive => $this->recursive($source),
            $source instanceof Values => new Plain\Rows(array_map(fn (array $row): array => array_map(fn (mixed $cell): Plain\Value => $this->cell($cell), array_values($row)), $source->rows), $source->columns),
            $source instanceof Union => $this->union($node, $source),
            $source instanceof SelectQuery && $node->sharedWith !== null => $this->entry(
                spl_object_id($node->sharedWith),
                null,
                array_map('strval', array_keys($source->getSelect())),
                $node->sharedWith,
            ),
            $source instanceof SelectQuery => $this->build($node),
            default => throw new LogicException('Unknown source ' . $source::class),
        };
    }

    /** INTERSECT / EXCEPT: every part selects the columns in the first part's order. */
    private function union(Node $node, Union $union): Plain\Union
    {
        $merged = $union->getOperator() === SetOperator::Union;
        $columns = $merged ? $node->unionColumns : array_fill_keys($union->getColumns(), SqlType::Unknown);
        $parts = [];

        foreach ($node->children as $part) {
            $parts[] = $this->build($part, function () use ($part, $columns): array {
                $select = $part->query()->getSelect();

                return array_filter(array_map(
                    fn (string $name): ?Plain\Value => isset($select[$name]) ? $this->at($part, $select[$name]->expression) : null,
                    array_combine(array_keys($columns), array_map('strval', array_keys($columns))),
                ));
            });
        }

        return new Plain\Union($union->getOperator(), $union->distinct, $parts, $columns, $node->unionKey);
    }

    /** A cell of Values reads no source: the row has none. */
    private function cell(mixed $value): Plain\Value
    {
        // a date, an interval: a value of its type, as anywhere else
        $value = $value instanceof AbstractType ? $value->expression : new Literal($value);

        if (Walk::sources($value) !== []) {
            throw new PlacementException(PlacementError::SourceNotInQuery, 'A cell of Values reads no source: a constant, a parameter or a function of them.');
        }

        return $this->at(new Node(new SelectQuery(), null, null), $value);
    }

    // ---------------------------------------------------------------- the tree and the attaching of subqueries

    /**
     * Occurrences of one query in a tree (the query itself, copy(), reuse()) that read the same rows go
     * to one WITH entry, written from a hidden node of their own (docs/queries.md, §1):
     * - copy() of a query that gives the same rows each time, and every reuse(), share;
     * - copy() of a query with randomness is written in place: evaluated once more, as asked;
     * - the query itself shares when a reuse() of it does, or when its rows are always the same.
     * Only an occurrence in FROM of a query that does not read its outside can be in WITH. One that must
     * share and cannot — a reuse() of rows that could differ — is refused (E15).
     */
    private function planSharing(Node $root): void
    {
        $groups = [];

        foreach ($this->descendants($root) as $node) {
            if ($node->isQuery() && !$node->query()->isHandle() && !$node->hidden && $node->parent !== null) {
                $query = $node->query()->getOrigin() ?? $node->query();
                $groups[spl_object_id($query)][] = $node;
            }
        }

        foreach ($groups as $members) {
            $query = $members[0]->query()->getOrigin() ?? $members[0]->query();
            $copies = array_filter($members, static fn (Node $m): bool => $m->query()->getOrigin() !== null);

            if ($copies === []) {
                continue;
            }

            $once = Repeat::differs($query);
            $reused = array_filter($copies, static fn (Node $m): bool => $m->query()->isReuse()) !== [];
            $alone = $this->readsOnlyItself($query);
            $share = [];

            foreach ($members as $member) {
                $isOriginal = $member->query()->getOrigin() === null;
                $must = $once && ($member->query()->isReuse() || ($isOriginal && $reused));
                $wants = !$once || $must;
                $can = $alone && !$member->inline && !$member->isUnionPart() && $member->joinType !== JoinType::Correlate;

                if ($must && !$can) {
                    throw new PlacementException(PlacementError::FeatureNotSupported, $alone
                        ? 'reuse() of a query whose rows could differ, used where WITH cannot be read (EXISTS, IN, a value, a union part).'
                        : 'reuse() of a query whose rows could differ and that reads its outside: WITH cannot hold it, and computing it twice could give other rows.');
                }

                if ($wants && $can) {
                    $share[] = $member;
                }
            }

            if (count($share) < 2) {
                continue; // read once: a subquery as always
            }

            $leader = new Node($query, $root, null, hidden: true);
            $leader->occurrence = true;
            $leader->copyNodes[spl_object_id($query)] = $leader;
            $this->buildChildren($leader, $leader);

            foreach ($share as $member) {
                $member->sharedWith = $leader;
                $leader->copyNodes[spl_object_id($member->source)] = $leader;

                foreach ($member->query()->getHandles() as $inner => $handle) {
                    if (isset($leader->copyNodes[$inner])) {
                        $leader->copyNodes[spl_object_id($handle)] = $leader->copyNodes[$inner];
                    }
                }
            }

            $leader->once = $once;
        }
    }

    /** @return list<Node> */
    private function descendants(Node $node): array
    {
        $result = [$node];

        foreach ($node->children as $child) {
            array_push($result, ...$this->descendants($child));
        }

        return $result;
    }

    /** The query reads nothing outside itself: it can be computed apart, in WITH. */
    private function readsOnlyItself(SelectQuery $query): bool
    {
        $inside = [];

        foreach (Walk::allSources($query) as $source) {
            $inside[spl_object_id($source)] = true;
        }

        foreach (Walk::subtreeExpressions($query) as $expression) {
            foreach (Walk::sources($expression) as $source) {
                if (!isset($inside[spl_object_id($source)])) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param Node|null $scope the nearest occurrence: sources inside it are its own nodes */
    private function buildChildren(Node $node, ?Node $scope = null): void
    {
        $source = $node->source;

        if ($source instanceof Union) {
            // UNION compares whole rows: also by the columns nobody reads outside
            foreach ($source->distinct && $source->getOperator() === SetOperator::Union ? $source->all() : [] as $name => $value) {
                if (array_filter($source->parts, static fn (SelectQuery $part): bool => !isset($part->getSelect()[$name])) === []) {
                    $node->unionColumns[$name] = $value->expression->sqlType();
                }
            }

            foreach ($source->parts as $part) {
                $node->children[] = $child = $this->register(new Node($part, $node, $this->nextAlias()), $scope);
                $this->buildChildren($child, $scope);
            }

            return;
        }

        if (!$source instanceof SelectQuery) {
            return;
        }

        foreach ($source->getJoins() as $join) {
            if ($join->type === JoinType::Correlate && !$join->source instanceof SelectQuery) {
                // A table attached as Correlate: its condition goes inside, one value per parent row.
                $wrapper = (new SelectQuery())->from($join->source, $join->on === null ? null : new BooleanType($join->on));
                $child = $this->register(new Node($wrapper, $node, $this->nextAlias(), JoinType::Correlate), $scope);
            } else {
                $within = $join->type === JoinType::Correlate && $join->on !== null
                    ? $this->within($join->source, $join->on) : null;

                if ($join->type === JoinType::Correlate && isset($this->aggregated[spl_object_id($join->source)]) && Walk::counted($join->source)) {
                    // COUNT of the last three orders: over a query of them, not in it, where it would count them all
                    $child = $this->register(new Node((new SelectQuery())->from($join->source), $node, $this->nextAlias(), JoinType::Correlate, $within === null ? $join->on : null), $scope);
                    $node->children[] = $child;
                    $this->buildChildren($child, $child->occurrence ? $child : $scope);
                    $child->children[0]->within = $within;
                    $child->children[0]->tally = $child;

                    continue;
                }

                $child = $this->register(new Node($join->source, $node, $this->nextAlias(), $join->type, $within === null ? $join->on : null), $scope);
                $child->within = $within ?? ($scope === null ? null : ($this->nodes[spl_object_id($join->source)] ?? null)?->within);
            }

            $node->children[] = $child;
            $this->buildChildren($child, $child->occurrence ? $child : $scope);
        }

        foreach (Walk::ownExpressions($source) as $expression) {
            foreach (Walk::subqueries($expression) as $subquery) {
                $existing = $scope === null ? ($this->nodes[spl_object_id($subquery)] ?? null) : ($scope->copyNodes[spl_object_id($subquery)] ?? null);

                if ($existing !== null && ($existing->parent === $node || $existing->joinType === JoinType::Correlate || $existing->tally !== null)) {
                    continue; // the same EXISTS used twice in one query; or the rows attached as Correlate: see onItsOwn()
                }

                $child = $this->register(new Node($subquery, $node, $this->nextAlias()), $scope);
                $child->inline = true;
                $child->filter = true;
                // some(), every() of rows attached as Correlate: read once more, by nodes of its own
                $child->occurrence = $child->occurrence || array_filter($subquery->getJoins(), function (\EugeneErg\Preparer\Query\Join $j) use ($scope): bool {
                    $attached = ($scope === null ? $this->nodes : $scope->copyNodes)[spl_object_id($j->source)] ?? null;

                    return $attached !== null && ($attached->joinType === JoinType::Correlate || $attached->tally !== null);
                }) !== [];
                $node->children[] = $child;
                $this->buildChildren($child, $child->occurrence ? $child : $scope);
            }
        }
    }

    /**
     * The condition of ->from($sub, $on, JoinType::Correlate): which rows of $sub are of this row of the parent, so
     * it goes inside $sub, as its WHERE does (C8). Null — it stays outside: of one row ($sub's limit: 1) it asks
     * whether that very row fits.
     */
    private function within(SelectQuery $query, Expression $on): ?Expression
    {
        if ($query->limit === 1 && $query->offset === 0) {
            return null;
        }

        $refused = match (true) {
            $query->limit !== null || $query->offset !== 0 => 'the rows are counted off (limit, offset) before it',
            $query->getDistinctOn() !== [] && array_filter(
                Walk::sources($on),
                static fn (Source $s): bool => in_array($s, Walk::subtreeSources($query), true) && array_diff(
                    Walk::columnsOf($on, $s),
                    ...array_map(static fn (AbstractType $v): array => $v->expression instanceof Field ? Walk::columnsOf($v->expression, $s) : [], $query->getDistinctOn()),
                ) !== [],
            ) !== [] => 'the first rows are chosen (DISTINCT ON) before it',
            Walk::countsOf($on, $query), Walk::windowsOf($on, $query) => 'it asks for an aggregate or a window of the subquery',
            Walk::subqueries($on) !== [] => 'it has a subquery of its own',
            $query->getGroupBy() !== [] || $query->getGrouping() !== null => array_filter(
                Walk::sources($on),
                static fn (Source $s): bool => in_array($s, Walk::subtreeSources($query), true) && array_diff(
                    Walk::columnsOf($on, $s),
                    ...array_map(static fn (AbstractType $g): array => $g->expression instanceof Field ? Walk::columnsOf($g->expression, $s) : [], $query->getGroupBy()),
                ) !== [],
            ) !== [] ? 'the subquery is not grouped by what it compares' : null,
            default => null,
        };

        return $refused === null ? $on : throw new PlacementException(
            PlacementError::LiftThroughDistinctOrGroup,
            sprintf('The condition of a correlated subquery stands outside it, and %s: put it into the where() of the subquery.', $refused),
        );
    }

    /**
     * Inside an occurrence (copy, reuse, a WITH body) a source is that occurrence's own node, and so is
     * every handle of it from of(); elsewhere it is the statement's.
     */
    private function register(Node $node, ?Node $scope = null): Node
    {
        $id = spl_object_id($node->source);

        if ($node->source instanceof SelectQuery && $node->source->isHandle()) {
            throw new InvalidArgumentException('A source from of() is read, not put into from(): put the copy itself there.');
        }

        if ($node->source instanceof SelectQuery && $node->source->getOrigin() !== null) {
            $node->occurrence = true;
            $node->copyNodes[spl_object_id($node->source->getOrigin())] = $node; // its own aggregates and windows
            $this->occurrences[] = $node;
        }

        $map = $scope === null ? $this->nodes : $scope->copyNodes;

        if (isset($map[$id])) {
            throw new PlacementException(PlacementError::SourceUsedTwice, 'A source object occurs twice in the query.');
        }

        if ($scope === null) {
            return $this->nodes[$id] = $node;
        }

        $scope->copyNodes[$id] = $node;
        $handle = $scope->isQuery() ? ($scope->query()->getHandles()[$id] ?? null) : null;

        if ($handle !== null) {
            $scope->copyNodes[spl_object_id($handle)] = $node;
            $this->nodes[spl_object_id($handle)] = $node;
        }

        return $node;
    }

    /**
     * The node of a source as seen from $from: inside a copy, the copy's own; else the statement's — the
     * query itself when it is there; else the one copy that has it. Several copies and not the query
     * itself: which one is meant is not guessed (E18).
     */
    private function find(Node $from, Source $source): ?Node
    {
        $id = spl_object_id($source);

        for ($n = $from; $n !== null; $n = $n->parent) {
            if (($n->originalOf !== null || $n->occurrence) && isset($n->copyNodes[$id])) {
                return $n->copyNodes[$id];
            }
        }

        if (isset($this->nodes[$id])) {
            return $this->nodes[$id];
        }

        $found = [];

        foreach ($this->occurrences as $occurrence) {
            $node = $occurrence->copyNodes[$id] ?? ($occurrence->query()->getOrigin() === $source ? $occurrence : null);

            if ($node !== null) {
                $found[spl_object_id($node)] = $node;
            }
        }

        if (count($found) > 1) {
            throw new PlacementException(PlacementError::AmbiguousCopy, 'A source of a query used through several copies.');
        }

        return $found === [] ? null : array_values($found)[0];
    }

    /** The child of $ancestor on the way down to $node. */
    private function childToward(Node $ancestor, Node $node): Node
    {
        for ($n = $node; $n->parent !== null; $n = $n->parent) {
            if ($n->parent === $ancestor) {
                if ($ancestor->isUnion()) {
                    throw new LogicException('Values from inside a union part are used through the union itself.');
                }

                return $n;
            }
        }

        throw new LogicException('Not a descendant.');
    }

    private function commonAncestor(Node $a, Node $b): Node
    {
        for ($n = $a; $n !== null; $n = $n->parent) {
            if ($n->isAncestorOrSelfOf($b)) {
                return $n;
            }
        }

        throw new LogicException('Nodes of different trees.');
    }

    /**
     * Values of this child are taken as scalar subqueries: it is not in FROM, or it is Correlate without
     * limit: 1 — one value per row is then checked by the database ("more than one row"), not guessed (Р10).
     */
    private function perRow(Node $child): bool
    {
        return $child->inline
            || ($child->joinType === JoinType::Correlate && $child->isQuery() && $child->query()->limit !== 1);
    }

    /** A query grouped for its parent, whose own select list and order are of single rows: it gives only what is asked of it. */
    private function onlyAsked(Node $q): bool
    {
        return $q->groupedForParent && ($q->originalOf !== null || !Walk::aggregates($q->query()));
    }

    /**
     * The same value as seen from $scope: by structure, or a column of one node reached two ways — the
     * source itself and its handle from of().
     */
    private function sameValue(Node $scope, Expression $a, Expression $b): bool
    {
        if ($a->identity() === $b->identity()) {
            return true;
        }

        if ($a instanceof Field && $b instanceof Field) {
            return $a->name === $b->name && $a->part === $b->part && $this->find($scope, $a->source) === $this->find($scope, $b->source);
        }

        if ($a instanceof Aggregate && $b instanceof Aggregate) {
            return $a::class === $b::class && $a->distinct === $b->distinct
                && ($a->value === null ? $b->value === null : $b->value !== null && $this->sameValue($scope, $a->value, $b->value))
                && $this->find($scope, $a->context) === $this->find($scope, $b->context);
        }

        return false;
    }

    /** @param Node|null $node where fields are resolved: a handle from of() and its original are one column */
    private function userAlias(SelectQuery $query, Expression $expression, ?Node $node = null): ?string
    {
        foreach ($query->getSelect() as $alias => $value) {
            if ($node === null ? $value->expression->identity() === $expression->identity() : $this->sameValue($node, $value->expression, $expression)) {
                return (string) $alias;
            }
        }

        return null;
    }

    /** Values of $q's own scope must be grouped when $q collapses its rows (П5, Р4). */
    private function isGrouped(Node $q, Expression $expression): bool
    {
        foreach ($q->query()->getGroupBy() as $group) {
            if ($this->sameValue($q, $group->expression, $expression)) {
                return true;
            }
        }

        if ($expression instanceof WindowFunction) {
            // Computed after grouping in its own query; from deeper down, it would pass through it ungrouped.
            $home = $this->find($q, $expression->window->context);

            return $home === null || $home === $q || $home === $q->originalOf || !$q->isAncestorOrSelfOf($home);
        }

        if ($expression instanceof Field) {
            $owner = $this->find($q, $expression->source)?->parent;

            // A value from outside $q is a constant for its rows; an unknown source fails later with E2.
            return $owner === null || !$q->isAncestorOrSelfOf($owner);
        }

        return match (true) {
            $expression instanceof FunctionCall => $expression->arguments->all(
                fn (Expression $a): bool => $this->isGrouped($q, $a),
            ),
            default => true,
        };
    }

    /**
     * The rows attached as Correlate, read inside an expression: a value, EXISTS. Joined as well (for their aggregates),
     * they are there grouped and without their link, which is the ON of the join — so here it is another reading of them.
     */
    private function onItsOwn(Node $context): Node
    {
        if ($context->inline || $context->joinType !== JoinType::Correlate && $context->tally === null) {
            return $context;
        }

        // nothing but values of it: it is not joined, the one reading is this
        if ($context->tally === null && $context->isQuery() && $context->query()->limit !== 1 && !isset($this->aggregated[spl_object_id($context->source)])
            && ($context->children[0] ?? null)?->tally !== $context) {
            return $context;
        }

        return $this->ownReadings[spl_object_id($context)] ??= (function () use ($context): Node {
            $copy = $this->cloneNode($context, $context->parent, JoinType::Correlate);
            $copy->inline = true;

            return $copy;
        })();
    }

    private function cloneNode(Node $context, ?Node $parent, JoinType $type): Node
    {
        $copy = new Node($context->source, $parent, $this->nextAlias(), $type, null, true);
        $copy->originalOf = $context;
        $copy->within = $context->within;
        $clones = [spl_object_id($context) => $copy];
        $this->copyChildren($context, $copy, $copy, $clones);

        // Inside copies of queries (and for their handles from of()), sources are the clones too.
        foreach ($this->descendants($context) as $original) {
            if ($original->occurrence) {
                $scope = $clones[spl_object_id($original)];

                foreach ($original->copyNodes as $id => $node) {
                    if (isset($clones[spl_object_id($node)])) {
                        $scope->copyNodes[$id] = $clones[spl_object_id($node)];
                    }
                }
            }
        }

        return $copy;
    }

    private function copyFor(Node $q, Node $context): Node
    {
        $key = spl_object_id($q) . ':' . spl_object_id($context);

        if (!isset($this->copies[$key])) {
            if (Repeat::differs($context->query()->getOrigin() ?? $context->query())) {
                throw new PlacementException(
                    PlacementError::FeatureNotSupported,
                    'An aggregate of a subquery with randomness, joined normally: it would be counted over another evaluation. Join it as Correlate, or aggregate inside it.',
                );
            }

            if (Walk::counted($context->query())) {
                throw new PlacementException(PlacementError::LiftThroughDistinctOrGroup, 'An aggregate over a subquery with limit, offset or distinct that is joined and multiplies the rows: attach it as Correlate, or aggregate (new SelectQuery())->from($sub).');
            }

            // The ON it was joined with becomes its keys: the copy is grouped by them, one row per match.
            $copy = $this->cloneNode($context, $q, $context->joinType);
            $copy->groupedForParent = true;
            $copy->onKeys = $context->on === null ? [] : $this->keysOf($copy, $context->on);
            $q->children[] = $copy;
            $this->copies[$key] = $copy;
        }

        return $this->copies[$key];
    }

    /** @param array<int, Node> $clones original node id => its clone */
    private function copyChildren(Node $from, Node $to, Node $scope, array &$clones): void
    {
        foreach ($from->children as $child) {
            $clone = new Node($child->source, $to, $this->nextAlias(), $child->joinType, $child->on, true);
            $clone->inline = $child->inline;
            $clone->filter = $child->filter;
            $clone->occurrence = $child->occurrence;
            $clone->within = $child->within;
            $clones[spl_object_id($child)] = $clone;
            $scope->copyNodes[spl_object_id($child->source)] = $clone;
            $to->children[] = $clone;
            $this->copyChildren($child, $clone, $child->occurrence ? $clone : $scope, $clones);
        }
    }

    /**
     * inner = outer AND …: the keys an aggregate copy is grouped by and joined on. Any other condition
     * would need the copy per parent row, where it is not grouped by anything (E4).
     *
     * @return list<array{Expression, Expression, bool}>
     */
    private function keysOf(Node $copy, Expression $on): array
    {
        $inside = function (Expression $e) use ($copy): ?bool {
            $sources = Walk::sources($e);

            if ($sources === []) {
                return null;
            }

            $in = array_map(function (Source $s) use ($copy): bool {
                $node = $this->find($copy, $s);

                return $node !== null && $copy->isAncestorOrSelfOf($node);
            }, $sources);

            return count(array_unique($in)) === 1 ? $in[0] : null;
        };
        $keys = [];

        foreach (Walk::conjuncts($on) as $condition) {
            [$left, $right] = $condition instanceof Equals && count($condition->arguments) === 2 ? $condition->arguments->toArray() : [null, null];
            $leftIn = $left === null ? null : $inside($left);
            $rightIn = $right === null ? null : $inside($right);

            if ($left === null || $right === null || $leftIn === null || $rightIn === null || $leftIn === $rightIn) {
                throw new PlacementException(
                    PlacementError::LiftThroughDistinctOrGroup,
                    'An aggregate of a subquery joined on a condition other than "its value = an outer value": put the condition inside the subquery.',
                );
            }

            $keys[] = $leftIn ? [$left, $right, true] : [$right, $left, false];
        }

        return $keys;
    }

    /** @return list<Node> children of $q, each after the branches it reads from (П4) */
    private function order(Node $q): array
    {
        $deps = [];
        $fromChildren = array_values(array_filter($q->children, static fn (Node $c): bool => !$c->inline));

        foreach ($fromChildren as $child) {
            $deps[spl_object_id($child)] = [];

            foreach ([...Walk::subtreeExpressions($child->source), ...$this->withins($child)] as $expression) {
                foreach (Walk::sources($expression) as $source) {
                    $node = $this->find($child, $source);

                    if ($node === null || !$q->isAncestorOrSelfOf($node) || $node === $q) {
                        continue;
                    }

                    $branch = $this->childToward($q, $node);

                    if (!$branch->inline && $branch !== $child && $branch !== $child->original()) {
                        $deps[spl_object_id($child)][spl_object_id($branch)] = true;
                    }
                }
            }
        }

        $ordered = [];
        $placed = [];

        while (count($ordered) < count($fromChildren)) {
            $next = null;

            foreach ($fromChildren as $child) {
                if (!isset($placed[spl_object_id($child)])
                    && array_diff_key($deps[spl_object_id($child)], $placed) === []
                ) {
                    $next = $child;
                    break;
                }
            }

            if ($next === null) {
                throw new PlacementException(PlacementError::DependencyCycle, 'Subqueries of one query refer to each other.');
            }

            $ordered[] = $next;
            $placed[spl_object_id($next)] = true;
        }

        return $ordered;
    }

    /** @return list<Expression> the conditions Correlate queries were attached with, of it and below it */
    private function withins(Node $node): array
    {
        return array_merge($node->within === null ? [] : [$node->within], ...array_map(fn (Node $n): array => $this->withins($n), $node->children));
    }

    /**
     * Conditions of a query that may tie it to the outside: the first source's ON and WHERE.
     *
     * @return list<Expression>
     */
    private function conditions(SelectQuery $query): array
    {
        $result = [];
        $first = $query->getJoins()[0] ?? null;

        if ($first?->on !== null) {
            array_push($result, ...Walk::conjuncts($first->on));
        }

        foreach ($query->getWhere() as $where) {
            array_push($result, ...Walk::conjuncts($where->expression));
        }

        return $result;
    }

    /** Decides Plain / Decorrelated / Lateral for a subquery that is not first in its parent's FROM (П3). */
    private function classify(Node $child): void
    {
        if (!$child->isQuery()) {
            return;
        }

        $original = $child->original();
        $query = $child->query();
        $outside = function (Source $s) use ($child, $original): bool {
            $node = $this->find($child, $s);

            return $node === null || (!$child->isAncestorOrSelfOf($node) && !$original->isAncestorOrSelfOf($node));
        };
        $looksOut = fn (Expression $e): bool => array_filter(Walk::sources($e), $outside) !== [];

        $conditions = [...$this->conditions($query), ...($child->within === null ? [] : Walk::conjuncts($child->within))];
        $correlated = array_values(array_filter($conditions, $looksOut));

        // Everything else in the subtree: its own expressions except the conditions, and all below it.
        $conditionSources = array_filter([$query->getJoins()[0]->on ?? null]);
        foreach ($query->getWhere() as $where) {
            $conditionSources[] = $where->expression;
        }
        $other = array_filter(
            Walk::ownExpressions($query),
            static fn (Expression $e): bool => !in_array($e, $conditionSources, true),
        );
        foreach ($query->getJoins() as $join) {
            array_push($other, ...Walk::subtreeExpressions($join->source));
        }
        foreach ($child->children as $inner) {
            array_push($other, ...$this->withins($inner));
        }

        if ($correlated === [] && array_filter($other, $looksOut) === []) {
            $child->kind = PlacementKind::Plain;

            return;
        }

        $simple = $query->limit === null && $query->offset === 0 && !$query->distinct && $query->getDistinctOn() === []
            && !Walk::aggregates($query) && array_filter($other, $looksOut) === [];
        $keys = [];

        foreach ($correlated as $condition) {
            if (!$simple || !$condition instanceof Equals || count($condition->arguments) !== 2) {
                $simple = false;
                break;
            }

            [$left, $right] = $condition->arguments->toArray();
            $leftOut = $looksOut($left) && Walk::sources($left) !== [] && array_filter(Walk::sources($left), fn ($s) => !$outside($s)) === [];
            $rightOut = $looksOut($right) && Walk::sources($right) !== [] && array_filter(Walk::sources($right), fn ($s) => !$outside($s)) === [];

            if ($leftOut === $rightOut || ($leftOut ? $looksOut($right) : $looksOut($left))) {
                $simple = false;
                break;
            }

            $keys[] = $leftOut ? [$right, $left, false] : [$left, $right, true];
        }

        if (!$simple) {
            $child->kind = PlacementKind::Lateral;

            return;
        }

        $child->kind = PlacementKind::Decorrelated;
        $child->keys = $keys;

        foreach ($correlated as $condition) {
            $child->consumed[(string) $condition->identity()] = true;
        }
    }
}
