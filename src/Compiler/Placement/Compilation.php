<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Access\AccessStatement;
use EugeneErg\Preparer\Compiler\Access\AccessRenderer;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Ddl\DdlRenderer;
use EugeneErg\Preparer\Compiler\Dialect\Dialect;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
use EugeneErg\Preparer\Expression\Aggregate\Avg;
use EugeneErg\Preparer\Expression\Aggregate\BoolAnd;
use EugeneErg\Preparer\Expression\Aggregate\BoolOr;
use EugeneErg\Preparer\Expression\Aggregate\StdDev;
use EugeneErg\Preparer\Expression\Aggregate\StringAgg;
use EugeneErg\Preparer\Expression\Aggregate\Variance;
use EugeneErg\Preparer\Expression\Aggregate\Count;
use EugeneErg\Preparer\Expression\Aggregate\Max;
use EugeneErg\Preparer\Expression\Aggregate\Min;
use EugeneErg\Preparer\Expression\Aggregate\Sum;
use EugeneErg\Preparer\Expression\Exists;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\AllOf;
use EugeneErg\Preparer\Expression\Function\AnyOf;
use EugeneErg\Preparer\Expression\Function\Divide;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\FunctionCall;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\IsNull;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;
use EugeneErg\Preparer\Expression\Function\Minus;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\Function\Plus;
use EugeneErg\Preparer\Expression\Function\RowOrder;
use EugeneErg\Preparer\Expression\Function\RowValue;
use EugeneErg\Preparer\Expression\Function\Times;
use EugeneErg\Preparer\Expression\Function\Between;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Expression\Function\Concat;
use EugeneErg\Preparer\Expression\Function\Extract;
use EugeneErg\Preparer\Expression\Function\In;
use EugeneErg\Preparer\Expression\Function\Length;
use EugeneErg\Preparer\Expression\Function\Like;
use EugeneErg\Preparer\Expression\Function\Lower;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Function\Operator;
use EugeneErg\Preparer\Expression\Function\Upper;
use EugeneErg\Preparer\Expression\InQuery;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Expression\Excluded;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\ColumnValue;
use EugeneErg\Preparer\Expression\Function\Random;
use EugeneErg\Preparer\Expression\Function\TypedValue;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Query\OnConflict;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Source\View;
use InvalidArgumentException;
use LogicException;

/**
 * One run of the compiler: builds the tree, places every expression (docs/placement.md, §3)
 * and assembles the SQL in the given dialect.
 *
 * Order matters: a query first resolves everything it needs (select, from/on, where, group by, having,
 * order by) — that registers the values its subqueries must lift — and only then renders the bodies of
 * its subqueries, dependents before the branches they depend on.
 *
 * @internal
 */
final class Compilation
{
    private const PARAM = "\0";

    private int $aliasCounter = 0;

    /** @var array<int, Node> source id => node, for the original tree */
    private array $nodes = [];

    /** @var list<int|float|string|bool|null|Param> */
    private array $params = [];

    /** @var array<string, SqlType|\EugeneErg\Preparer\Expression\ArrayOf|\EugeneErg\Preparer\Expression\RangeOf|\EugeneErg\Preparer\Schema\ColumnType> result columns: alias => type */
    private array $columns = [];

    /** @var array<int, true> ids of the queries whose aggregates the statement takes */
    private array $aggregated = [];

    /** @var array<string, Node> "query id:context id" => copy made for an aggregate */
    private array $copies = [];

    /** The compilation of the whole statement, when this one compiles a WITH entry of it. */
    private ?self $root = null;

    /**
     * WITH entries, by the id of the query or recursive definition they hold.
     *
     * @var array<int, array{name: string, body: string|null, columns: list<string>, leader: Node|null, owner: self|null, once: bool|null, deps: array<int, true>}>
     */
    private array $with = [];

    /** @var list<int> entries whose body is being written, innermost last */
    private array $writing = [];

    /** @var array<int, Node> node id => its reading inside expressions: onItsOwn() */
    private array $ownReadings = [];

    /** @var list<Node> occurrences of queries (copy, reuse) in this compilation's trees */
    private array $occurrences = [];

    /** @var array<int, int> while a recursive entry is written: definition id => the entry its step reads */
    private array $recursiveSelf = [];

    private int $cteCounter = 0;

    private bool $recursive = false;

    /** A full-text search is in the statement (docs/search.md). */
    private bool $searches = false;

    /** @var array<string, true> conditions that are an OR: in parentheses next to others */
    private array $loose = [];

    /** A STRING_AGG / GROUP_CONCAT is in the statement: MySQL lifts its length limit for it. */
    private bool $longConcat = false;

    /** @var array<int, true> indexes in $params of secret values */
    private array $secretParams = [];

    /** @var list<string> secret values written into the text, as written */
    private array $secretTexts = [];

    /** In an upsert's update: how the new row's column is written (sprintf with the quoted column). */
    private ?string $excluded = null;

    /**
     * Grouping sets written by hand (MySQL has none): per query node, the alias of the set number k and, per
     * grouped value, the sets it is not in — there it reads NULL (docs/functions.md).
     *
     * @var array<int, array{string, array<string, list<int>>, int}|false>
     */
    private array $groupingMasks = [];

    /** @var array<int, true> nodes reading their rows (WHERE, ON) or inside an aggregate: no mask */
    private array $unmasked = [];

    /**
     * @param bool $inline values written into the text instead of parameters (DDL, views)
     * @param bool $bare columns without the source alias (CHECK, DEFAULT, index expressions)
     */
    public function __construct(
        private readonly Dialect $dialect,
        private readonly bool $inline = false,
        private readonly bool $bare = false,
    ) {
    }

    /** A query as text with its values written in: for views and CREATE TABLE … AS. */
    public function selectSql(SelectQuery $query): string
    {
        $body = $this->renderQuery($this->tree($query));

        return $this->withClause() . $body;
    }

    /** An expression over one table, its columns bare: for CHECK, DEFAULT and indexes. */
    public function expressionSql(Expression $expression, ?Table $table): string
    {
        $query = new SelectQuery();

        if ($table !== null) {
            $query->from($table);
        }

        return $this->ref($this->tree($query), $expression);
    }

    public function compile(Statement $statement): CompiledQuery
    {
        if ($statement instanceof AccessStatement) {
            [$statements, $secrets] = (new AccessRenderer($this->dialect))->render($statement);

            return new CompiledQuery(
                implode(";\n", $statements),
                [],
                [],
                count($statements) > 1 ? $statements : [],
                [],
                $secrets,
                $this->dialect->literal(...),
            );
        }

        if ($statement instanceof DdlStatement) {
            $statements = (new DdlRenderer($this->dialect))->render($statement);

            return new CompiledQuery(implode(";\n", $statements), [], [], count($statements) > 1 ? $statements : []);
        }

        $this->columns = self::resultColumns($statement);

        if ($statement instanceof InsertQuery) {
            return $this->finish($this->hinted($this->renderInsert($statement))); // WITH goes where the dialect wants it
        }

        $sql = match (true) {
            $statement instanceof SelectQuery => $this->renderQuery($this->tree($statement)),
            $statement instanceof ModifyingQuery => $this->renderModifying($statement),
            default => throw new LogicException('Unknown statement ' . $statement::class),
        };
        $with = $this->withClause();

        return $this->finish($with . $this->hinted($sql));
    }

    /** The dialect's hint for the whole statement, after its first word (MySQL: SET_VAR). */
    private function hinted(string $sql): string
    {
        $hint = $this->longConcat ? $this->dialect->longConcatHint() : '';

        return $hint === '' ? $sql : (string) preg_replace('/^(\w+) /', '$1 ' . $hint . ' ', $sql, 1);
    }

    // ---------------------------------------------------------------- WITH

    /**
     * A WITH entry's name; using it inside another entry's body makes that one depend on it.
     *
     * @param list<string> $columns
     */
    private function withEntry(int $id, ?string $name, array $columns, ?Node $leader = null, ?bool $once = null): string
    {
        $root = $this->root ?? $this;
        $current = $root->writing === [] ? null : $root->writing[count($root->writing) - 1];

        if (!isset($root->with[$id])) {
            $name ??= 'w' . ++$root->cteCounter;

            foreach ($root->with as $entry) {
                if ($entry['name'] === $name) {
                    throw new InvalidArgumentException(sprintf('Two different queries are named "%s" in WITH.', $name));
                }
            }

            $root->with[$id] = [
                'name' => $name,
                'body' => null,
                'columns' => $columns,
                'leader' => $leader,
                'owner' => $leader === null ? null : $this,
                'once' => $once,
                'deps' => [],
            ];
        }

        $name = $root->with[$id]['name'];

        if ($current !== null && $current !== $id && isset($root->with[$current])) {
            $entry = $root->with[$current];
            $entry['deps'][$id] = true;
            $root->with[$current] = $entry;
        }

        return $name;
    }

    /** @param callable(): string $write */
    private function writeEntry(int $id, callable $write): void
    {
        $root = $this->root ?? $this;

        if ($root->with[$id]['body'] !== null || in_array($id, $root->writing, true)) {
            return; // written, or being written: a recursive query reading itself
        }

        $root->writing[] = $id;
        $body = $write();
        array_pop($root->writing);
        $root->with[$id]['body'] = $body;
    }

    /**
     * WITH RECURSIVE "name" (columns) AS (anchor UNION [ALL] step). A copy() with randomness has an entry
     * of its own; while an entry is written, the step's reference to itself means that entry.
     */
    private function recursiveName(Recursive $source): string
    {
        $root = $this->root ?? $this;
        $definition = $source->getDefinition();
        $definitionId = spl_object_id($definition);

        if (isset($root->recursiveSelf[$definitionId])) {
            return $this->withEntry($root->recursiveSelf[$definitionId], null, []);
        }

        $separate = $source->isSeparate()
            && ($this->nondeterministic($definition->query) || $this->nondeterministic($definition->step));
        $id = $separate ? spl_object_id($source) : $definitionId;
        $columns = array_map('strval', array_keys($definition->query->getSelect()));
        $name = $this->withEntry($id, $separate ? null : $definition->name, $columns);
        $root->recursive = true;
        $this->writeEntry($id, function () use ($root, $definition, $definitionId, $id, $columns): string {
            $root->recursiveSelf[$definitionId] = $id;

            try {
                return $this->child()->compileBody($definition->query, $columns)
                    . ($definition->distinct ? ' UNION ' : ' UNION ALL ')
                    . $this->child()->compileBody($definition->step, $columns);
            } finally {
                unset($root->recursiveSelf[$definitionId]);
            }
        });

        return $name;
    }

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

            $once = $this->nondeterministic($query);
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

            if ($once && !$this->dialect->computesWithOnce()) {
                throw new PlacementException(PlacementError::FeatureNotSupported, 'The same rows of a query with randomness, read twice: this version is not known to compute WITH once.');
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

    /**
     * Two evaluations could give different rows: Sql::random(), limit/offset or an order-dependent window
     * without a full order (by a unique key of the only table), SKIP LOCKED. Unsure counts as yes.
     */
    private function nondeterministic(SelectQuery $query): bool
    {
        foreach (Walk::allSources($query) as $source) {
            if ($source instanceof Recursive) {
                $definition = $source->getDefinition();

                if ($this->nondeterministic($definition->query) || $this->nondeterministic($definition->step)) {
                    return true;
                }
            }

            if (!$source instanceof SelectQuery) {
                continue;
            }

            if (($source->limit !== null || $source->offset > 0 || $source->getDistinctOn() !== [])
                && !$this->fullOrder($source, array_map(static fn (Order $o): Expression => $o->value, $source->getOrderBy()))
            ) {
                return true;
            }

            if (($source->getLock()[1] ?? null) === LockWait::SkipLocked) {
                return true;
            }

            foreach (Walk::ownExpressions($source) as $expression) {
                if ($this->volatile($expression)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function volatile(Expression $expression): bool
    {
        if ($expression instanceof Random) {
            return true;
        }

        if ($expression instanceof WindowFunction) {
            $window = $expression->window;
            $byOrder = in_array($expression->name, ['ROW_NUMBER', 'NTILE', 'LAG', 'LEAD', 'FIRST_VALUE', 'LAST_VALUE', 'NTH_VALUE'], true)
                || ($window->frame[0] ?? null) === 'ROWS';

            if ($byOrder && !$this->fullOrder($window->context, [...$window->partition, ...array_map(static fn (Order $o): Expression => $o->value, $window->order)])) {
                return true;
            }

            return array_filter(Walk::windowParts($expression), $this->volatile(...)) !== [];
        }

        return match (true) {
            $expression instanceof FunctionCall => $expression->arguments->any(fn (Expression $a): bool => $this->volatile($a)),
            $expression instanceof Aggregate => $expression->value !== null && $this->volatile($expression->value),
            $expression instanceof InQuery => $this->volatile($expression->value),
            default => false,
        };
    }

    /** @param list<Expression> $order the rows of $query are fully ordered: the order holds a key of its only table */
    private function fullOrder(SelectQuery $query, array $order): bool
    {
        $joins = $query->getJoins();

        if (count($joins) !== 1 || !$joins[0]->source instanceof Table) {
            return false;
        }

        $table = $joins[0]->source;
        $names = [];

        foreach ($order as $expression) {
            if ($expression instanceof Field && $expression->source === $table) {
                $names[] = $expression->name;
            }
        }

        foreach ($table->getKeys() as $key) {
            if (array_diff($key, $names) === []) {
                return true;
            }
        }

        return false;
    }

    private function child(): self
    {
        $child = new self($this->dialect, $this->inline);
        $child->root = $this->root ?? $this;

        return $child;
    }

    /**
     * @param list<string>|null $columns select these, by name and in this order (the parts of a recursive
     *     one); a bare value there is cast to its type, which the column then has in every row
     */
    private function compileBody(SelectQuery $query, ?array $columns = null): string
    {
        $node = $this->tree($query);

        if ($columns === null) {
            return $this->renderQuery($node);
        }

        $select = array_map(
            function (string $c) use ($node, $query): string {
                $expression = $query->getSelect()[$c]->expression;
                $sql = $this->ref($node, $expression);

                if ($expression instanceof Literal || $expression instanceof Param) {
                    $sql = 'CAST(' . $sql . ' AS ' . $this->dialect->castType($expression->sqlType()) . ')';
                }

                return $sql . ' AS ' . $this->dialect->quote($c);
            },
            $columns,
        );

        return $this->renderQuery($node, $select);
    }

    private function withClause(): string
    {
        // Shared queries are written last: by now every value lifted out of them is known.
        do {
            $missing = false;

            foreach (array_keys($this->with) as $id) {
                $entry = $this->with[$id];

                if ($entry['body'] === null && $entry['leader'] !== null && $entry['owner'] !== null) {
                    $missing = true;
                    $owner = $entry['owner'];
                    $leader = $entry['leader'];
                    $this->writeEntry($id, static fn (): string => $owner->renderQuery($leader));
                }
            }
        } while ($missing); // a body may read other shared queries

        if ($this->with === []) {
            return '';
        }

        // Each entry after the ones it reads; otherwise in order of first use.
        $ordered = [];

        while (count($ordered) < count($this->with)) {
            foreach ($this->with as $id => $entry) {
                if (!isset($ordered[$id]) && array_diff_key($entry['deps'], $ordered, [$id => true]) === []) {
                    $ordered[$id] = $entry;
                    continue 2;
                }
            }

            throw new PlacementException(PlacementError::DependencyCycle, 'Queries in WITH read each other.');
        }

        $items = [];

        foreach ($ordered as $entry) {
            $items[] = $this->dialect->quote($entry['name'])
                . ($this->recursive ? ' (' . implode(', ', array_map($this->dialect->quote(...), $entry['columns'])) . ')' : '')
                . ' AS' . ($entry['once'] === null ? '' : $this->dialect->withMaterialized($entry['once']))
                . ' (' . $entry['body'] . ')';
        }

        return 'WITH ' . ($this->recursive ? 'RECURSIVE ' : '') . implode(', ', $items) . ' ';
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

    // ---------------------------------------------------------------- INSERT / UPDATE / DELETE

    private function renderInsert(InsertQuery $insert): string
    {
        $set = $insert->getSet();
        $selectsItself = $set === [] && $insert->source instanceof SelectQuery && $insert->source->getSelect() !== [];
        $rows = $this->valuesRows($insert);
        $names = match (true) {
            $selectsItself => array_map('strval', array_keys($insert->source->getSelect())),
            $set === [] && $insert->source instanceof Values => $insert->source->columns,
            default => array_map('strval', array_keys($set)),
        };
        $columns = array_map($this->dialect->quote(...), $names);
        $head = 'INSERT INTO ' . $this->table($insert->into) . ' (' . implode(', ', $columns) . ')';

        if ($rows !== null) {
            // from Values: the rows themselves, INSERT … VALUES (…), (…)
            $scope = $this->tree(self::withSubqueries(new SelectQuery(), array_merge(...$rows)));
            $body = ' VALUES ' . implode(', ', array_map(
                fn (array $row): string => '(' . implode(', ', array_map(
                    fn (string $column, Expression $value): string => $this->ref($scope, $this->into($insert->into, $column, $value)),
                    $names,
                    $row,
                )) . ')',
                $rows,
            ));
        } elseif ($selectsItself) {
            // INSERT INTO t (cols) SELECT …: the query's own select list, named after the columns.
            $body = ' ' . $this->renderQuery($this->tree($insert->source));
        } elseif ($insert->source === null) {
            $scope = $this->tree(self::withSubqueries(new SelectQuery(), array_map(static fn (AbstractType $v): Expression => $v->expression, array_values($set))));
            $values = array_map(
                fn (string $column, $v): string => $this->ref($scope, $this->into($insert->into, $column, $v->expression)),
                $names,
                array_values($insert->getSet()),
            );
            $body = ' VALUES (' . implode(', ', $values) . ')';
        } else {
            $set = [];

            foreach ($insert->getSet() as $column => $value) {
                $set[$column] = AbstractType::of($this->into($insert->into, (string) $column, $value->expression));
            }

            $body = ' ' . $this->renderQuery($this->tree((new SelectQuery())->from($insert->source)->select($set)));
        }

        $returning = [];

        foreach ($insert->getReturning() as $alias => $value) {
            $field = $value->expression;

            if (!$field instanceof Field || $field->source !== $insert->into) {
                throw new PlacementException(PlacementError::SourceNotInQuery, 'INSERT … RETURNING takes columns of the inserted table only.');
            }

            $returning[] = $this->dialect->quote($field->name) . ' AS ' . $this->dialect->quote((string) $alias);
        }

        $conflict = '';

        if ($insert->getOnConflict() !== null) {
            [$body, $conflict] = $this->renderOnConflict($insert, $insert->getOnConflict(), $names, $body, $insert->source === null || $rows !== null);
        }

        $with = $this->withClause();

        return ($this->dialect->withInsideInsert() ? $head . ' ' . $with . ltrim($body) : $with . $head . $body)
            . $conflict . $this->returning($returning);
    }

    /**
     * ON CONFLICT … DO NOTHING / DO UPDATE in PostgreSQL; ON DUPLICATE KEY UPDATE in MySQL, which reacts
     * to any unique key: a key is named there only when the schema shows it is the only one a new row can
     * break (E15 otherwise). The new row is the row alias `excluded` (VALUES(col) before 8.0.19).
     *
     * @param list<string> $inserted
     * @return array{string, string} the body (MySQL names the new row in it) and the clause
     */
    private function renderOnConflict(InsertQuery $insert, OnConflict $conflict, array $inserted, string $body, bool $values): array
    {
        $into = $insert->into;
        $postgres = $this->dialect->supportsOnConflict();

        if (!$postgres && $conflict->columns !== []) {
            $this->checkOnlyKey($into, $conflict->columns, $inserted);
        }

        $child = $this->child();
        $scope = $child->tree(self::withSubqueries(
            (new SelectQuery())->from($into),
            array_map(static fn (AbstractType $v): Expression => $v->expression, $conflict->set ?? []),
        ));
        $scope->children[0]->qualifier = $this->table($into);
        $alias = $this->dialect->quote('excluded');

        if ($postgres) {
            $child->excluded = 'EXCLUDED.%s';
        } elseif ($values && !$this->dialect->supportsRowAlias()) {
            $child->excluded = 'VALUES(%s)';
        } elseif ($values) {
            $child->excluded = $alias . '.%s';
            $body .= ' AS ' . $alias;
        } else {
            $child->excluded = $alias . '.%s';
            $body = ' SELECT * FROM (' . ltrim($body) . ') AS ' . $alias;
        }

        $quotedTable = $this->table($into);

        if ($conflict->set === null) {
            if ($postgres) {
                $target = $conflict->columns === [] ? '' : ' (' . implode(', ', array_map($this->dialect->quote(...), $conflict->columns)) . ')';

                return [$body, ' ON CONFLICT' . $target . ' DO NOTHING'];
            }

            $column = $quotedTable . '.' . $this->dialect->quote($conflict->columns[0] ?? $inserted[0]);

            return [$body, ' ON DUPLICATE KEY UPDATE ' . $column . ' = ' . $column]; // changes nothing
        }

        $condition = $conflict->where === null || $postgres ? null : $child->ref($scope, $conflict->where->expression);
        $assignments = [];

        foreach ($this->assignmentOrder($conflict->set, $into, $conflict->where) as $column => $value) {
            $sql = $child->ref($scope, $this->into($insert->into, (string) $column, $value->expression));

            if ($condition !== null) {
                $sql = 'CASE WHEN ' . $condition . ' THEN ' . $sql . ' ELSE ' . $quotedTable . '.' . $this->dialect->quote($column) . ' END';
            }

            $assignments[] = $this->dialect->quote($column) . ' = ' . $sql;
        }

        if (!$postgres) {
            return [$body, ' ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments)];
        }

        return [$body, ' ON CONFLICT (' . implode(', ', array_map($this->dialect->quote(...), $conflict->columns)) . ') DO UPDATE SET '
            . implode(', ', $assignments)
            . ($conflict->where === null ? '' : ' WHERE ' . $child->ref($scope, $conflict->where->expression))];
    }

    /**
     * MySQL: the unique keys a new row can break are exactly $key. A key cannot be broken when one of its
     * columns is generated (identity) and not inserted.
     *
     * @param list<string> $key
     * @param list<string> $inserted
     */
    private function checkOnlyKey(Table $into, array $key, array $inserted): void
    {
        if ($into->getColumns() === []) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                'MySQL reacts to a conflict on any unique key of "%s", and its keys are unknown: give the table its columns.',
                $into->getName(),
            ));
        }

        $keys = $into->getKeys();

        $possible = [];

        foreach ($keys as $columns) {
            foreach ($columns as $name) {
                if ($into->getColumns()[$name]->identity && !in_array($name, $inserted, true)) {
                    continue 2;
                }
            }

            sort($columns);
            $possible[implode(', ', $columns)] = true;
        }

        sort($key);

        if (array_keys($possible) !== [implode(', ', $key)]) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                'MySQL reacts to a conflict on any unique key; a new row of "%s" can break (%s), not only (%s).',
                $into->getName(),
                implode('), (', array_keys($possible)),
                implode(', ', $key),
            ));
        }
    }

    /**
     * Assignments in an order where each value reads the columns before any is changed: MySQL assigns
     * left to right, and a value reading a column assigned before it would see the new value. A column
     * read by others goes after them; columns reading each other cannot be ordered (E15).
     *
     * @param array<string, \EugeneErg\Preparer\Type\AbstractType> $set
     * @return array<string, \EugeneErg\Preparer\Type\AbstractType>
     */
    private function assignmentOrder(array $set, Table $target, ?BooleanType $where = null): array
    {
        if (!$this->dialect->assignsInOrder()) {
            return $set;
        }

        $columns = array_map('strval', array_keys($set));
        $common = $where === null ? [] : Walk::columnsOf($where->expression, $target);
        $before = []; // column => columns it must be assigned before

        foreach ($set as $column => $value) {
            foreach ([...Walk::columnsOf($value->expression, $target), ...$common] as $read) {
                if ($read !== (string) $column && isset($set[$read])) {
                    $before[(string) $column][$read] = true; // (string) $column reads $read: assign it first
                }
            }
        }

        $ordered = [];

        while (count($ordered) < count($columns)) {
            $next = null;

            foreach ($columns as $column) {
                if (isset($ordered[$column])) {
                    continue;
                }

                // $column may go now unless an unplaced column reads it
                foreach ($columns as $reader) {
                    if (!isset($ordered[$reader]) && $reader !== $column && isset($before[$reader][$column])) {
                        continue 2;
                    }
                }

                $next = $column;
                break;
            }

            if ($next === null) {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                    'MySQL assigns columns one by one, and %s read each other: there is no order in which each reads the old values.',
                    implode(', ', array_diff($columns, array_keys($ordered))),
                ));
            }

            $ordered[$next] = $set[$next];
        }

        return $ordered;
    }

    /**
     * UPDATE / DELETE through the same placement as SELECT (docs/placement.md, §8). The target is the
     * first source of a query. An Inner source whose values are used (set, returning) becomes a scalar
     * subquery per target row — the database itself fails if there is more than one candidate — plus
     * EXISTS on it, so that rows without a match stay untouched, as with a join. Inner sources only
     * filtered on become one EXISTS (…). Correlate sources are scalar subqueries.
     */
    private function renderModifying(ModifyingQuery $statement): string
    {
        $used = [];

        foreach (array_merge($statement instanceof UpdateQuery ? $statement->getSet() : [], $statement->getReturning()) as $value) {
            foreach (Walk::sources($value->expression) as $source) {
                $used[spl_object_id($source)] = true;
            }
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

        if ($statement instanceof UpdateQuery) {
            self::withSubqueries($root, array_map(static fn (AbstractType $v): Expression => $v->expression, $statement->getSet()));
        }

        $scope = $this->tree($root, array_map(
            static fn (AbstractType $v): Expression => $v->expression,
            [...array_values($statement instanceof UpdateQuery ? $statement->getSet() : []), ...array_values($statement->getReturning())],
        ));

        foreach ($scope->children as $child) {
            if ($child->joinType === JoinType::Correlate) {
                $child->inline = true; // one value per target row: a scalar subquery
            }
        }

        $target = $scope->children[0];
        $set = [];

        if ($statement instanceof UpdateQuery) {
            foreach ($this->assignmentOrder($statement->getSet(), $statement->target) as $column => $value) {
                $set[] = $this->dialect->quote($column) . ' = ' . $this->ref($scope, $this->into($statement->target, (string) $column, $value->expression));
            }
        }

        $returning = [];

        foreach ($statement->getReturning() as $alias => $value) {
            $returning[] = $this->ref($scope, $value->expression) . ' AS ' . $this->dialect->quote((string) $alias);
        }

        $where = [];
        $this->renderQuery($scope, ['1'], $where);
        $table = $this->table($statement->target);
        $alias = $this->dialect->quote((string) $target->alias);
        $head = $statement instanceof DeleteQuery
            ? $this->dialect->deleteFrom($table, $alias)
            : 'UPDATE ' . $table . ' AS ' . $alias . ' SET ' . implode(', ', $set);

        return $head . ($where === [] ? '' : ' WHERE ' . $this->allOf($where)) . $this->returning($returning);
    }

    /** @param list<string> $items */
    private function returning(array $items): string
    {
        if ($items === []) {
            return '';
        }

        if (!$this->dialect->supportsReturning()) {
            throw new PlacementException(PlacementError::ReturningNotSupported, 'RETURNING.');
        }

        return ' RETURNING ' . implode(', ', $items);
    }

    private function table(Table|View $table): string
    {
        return ($table->getSchema() === null ? '' : $this->dialect->quote($table->getSchema()) . '.') . $this->dialect->quote($table->getName());
    }

    // ---------------------------------------------------------------- tree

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



    private function nextAlias(): string
    {
        $root = $this->root ?? $this;

        return 't' . ++$root->aliasCounter;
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

    // ---------------------------------------------------------------- placement

    /** SQL for $expression evaluated in the scope of query node $q. */
    private function ref(Node $q, Expression $expression): string
    {
        $root = $this->root ?? $this;
        $mask = isset($root->unmasked[spl_object_id($q)]) ? null : $this->groupingMask($q);

        if ($mask !== null) {
            [$k, $lacking] = $mask;

            if ($expression instanceof Call && $expression->fn === Func::Grouping) {
                $sets = $lacking[(string) $expression->arguments->getOrNull(0)?->identity()] ?? [];

                return $sets === [] ? '0' : "CASE WHEN $k IN (" . implode(', ', $sets) . ') THEN 1 ELSE 0 END';
            }

            if (isset($lacking[(string) $expression->identity()]) && $lacking[(string) $expression->identity()] !== []) {
                $root->unmasked[spl_object_id($q)] = true;

                try {
                    $plain = $this->ref($q, $expression);
                } finally {
                    unset($root->unmasked[spl_object_id($q)]);
                }

                return "CASE WHEN $k IN (" . implode(', ', $lacking[(string) $expression->identity()]) . ") THEN NULL ELSE $plain END";
            }

            if ($expression instanceof Aggregate) {
                $root->unmasked[spl_object_id($q)] = true; // an aggregate reads the rows as they are

                try {
                    return $this->ref($q, $expression);
                } finally {
                    unset($root->unmasked[spl_object_id($q)]);
                }
            }
        }

        return match (true) {
            $expression instanceof Literal => $expression->moment
                ? $this->dialect->moment($this->param($expression->value, $expression->secret))
                : $this->param($expression->value, $expression->secret),
            $expression instanceof RawSql => $expression->family === $this->dialect->family()
                ? $expression->sql
                : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('SQL of %s read from the database: %s', $expression->family, $expression->sql)),
            $expression instanceof Param => $this->param($expression),
            $expression instanceof Field => $this->refField($q, $expression),
            $expression instanceof Aggregate => $this->refAggregate($q, $expression),
            $expression instanceof InQuery => $this->renderInQuery($q, $expression),
            $expression instanceof \EugeneErg\Preparer\Expression\ArrayQuery => 'COALESCE((' . $this->renderQuery(
                $this->find($q, $expression->query) ?? throw new LogicException('ARRAY of an unknown query.'),
            ) . '), ' . $this->dialect->arrayValue([], $expression->of) . ')',
            $expression instanceof \EugeneErg\Preparer\Expression\ValueQuery => '(' . $this->renderQuery(
                $this->find($q, $expression->query) ?? throw new LogicException('A value of an unknown query.'),
            ) . ')',
            $expression instanceof \EugeneErg\Preparer\Expression\DefaultValue => 'DEFAULT',
            $expression instanceof Exists => 'EXISTS (' . $this->dialect->semijoin($this->renderQuery(
                $this->onItsOwn($this->find($q, $expression->query) ?? throw new LogicException('EXISTS of an unknown query.')),
                ['1'],
            )) . ')',
            $expression instanceof FunctionCall => $this->renderFunction($q, $expression),
            $expression instanceof WindowFunction => $this->refWindow($q, $expression),
            $expression instanceof Excluded => $this->excluded === null
                ? throw new LogicException('excluded() is a value of onConflictUpdate() only.')
                : sprintf($this->excluded, $this->dialect->quote($expression->column)),
            default => throw new LogicException('Unknown expression ' . $expression::class),
        };
    }

    /** A condition that may stand next to others: allOf() joins them. */
    private function condition(Node $q, Expression $condition): string
    {
        $sql = $this->ref($q, $condition);

        if ($condition instanceof AnyOf || $condition instanceof RawSql) {
            $root = $this->root ?? $this;
            $root->loose[$sql] = true;
        }

        return $sql;
    }

    /**
     * Conditions joined by AND: an OR among them in parentheses, as AND binds tighter; alone it needs none.
     *
     * @param list<string> $conditions
     */
    private function allOf(array $conditions): string
    {
        $loose = ($this->root ?? $this)->loose;

        return implode(' AND ', count($conditions) < 2 ? $conditions : array_map(
            static fn (string $sql): string => isset($loose[$sql]) ? '(' . $sql . ')' : $sql,
            $conditions,
        ));
    }

    private function refField(Node $q, Field $field): string
    {
        $node = $this->find($q, $field->source)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, sprintf('Field "%s" belongs to a source that is not in the query.', $field->name));
        // a column of a subquery by its name: inside the subquery it is what is selected so
        $selected = $node->isQuery() ? $node->query()->getSelect()[$field->name] ?? throw new PlacementException(
            PlacementError::SourceNotInQuery,
            sprintf('The query selects no "%s".', $field->name),
        ) : null;

        if ($selected !== null && $node->isAncestorOrSelfOf($q)) {
            return $this->ref($node, $selected->expression);
        }

        $owner = $node->parent ?? throw new LogicException('A field of the root query.');

        if ($owner === $q) {
            if ($selected !== null && $this->perRow($node)) {
                return $this->scalar($node, $selected->expression);
            }

            // the one row of a Correlate query: joined for what is asked of it, not for its list
            if ($selected !== null && $node->joinType === JoinType::Correlate) {
                return $this->column($node, $this->registerColumn($node, $selected->expression));
            }

            if ($node->isUnion()) {
                return $this->refUnionField($node, $field);
            }

            $type = $field->columnType();
            $sql = $this->column($node, $field->name);

            // a column kept in another form is read as what its type says (bit(n) as a number…)
            return $type === null ? $sql : $this->dialect->readColumn($type, $sql);
        }

        return $this->refElsewhere($q, $owner, $field);
    }

    /** A window function is computed in its query and taken from there like a column (docs/queries.md, §3). */
    private function refWindow(Node $q, WindowFunction $function): string
    {
        $home = $this->find($q, $function->window->context)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, 'A window of a query that is not in the tree.');

        if ($home === $q || $home === $q->originalOf) {
            return $this->renderWindow($q, $function);
        }

        if ($home->isAncestorOrSelfOf($q)) {
            throw new PlacementException(PlacementError::WindowInFilter, 'A window function is used inside a subquery of its own query.');
        }

        return $this->refElsewhere($q, $home, $function);
    }

    private function renderWindow(Node $q, WindowFunction $function): string
    {
        $arguments = array_map(fn (Expression $a): string => $this->ref($q, $a), $function->arguments);
        array_push($arguments, ...array_map('strval', $function->numbers));

        if ($function->default !== null) {
            $arguments[] = $this->ref($q, $function->default); // takes the value's type in both databases
        }

        $window = $function->window;
        $over = [];

        if ($window->partition !== []) {
            $over[] = 'PARTITION BY ' . implode(', ', array_map(fn (Expression $e): string => $this->ref($q, $e), $window->partition));
        }

        if ($window->order !== []) {
            $over[] = 'ORDER BY ' . implode(', ', array_map(
                fn (Order $o): string => $this->orderItem($q, $o),
                $window->order,
            ));
        }

        if ($window->frame !== null) {
            [$kind, $start, $end] = $window->frame;
            $over[] = $kind . ' BETWEEN ' . self::frameBound($start, 'UNBOUNDED PRECEDING') . ' AND ' . self::frameBound($end, 'UNBOUNDED FOLLOWING');
        }

        $name = $function->name === 'COUNT' && $arguments === [] ? 'COUNT(*)' : $function->name . '(' . implode(', ', $arguments) . ')';

        return $name . ' OVER (' . implode(' ', $over) . ')';
    }

    private static function frameBound(?int $offset, string $unbounded): string
    {
        return match (true) {
            $offset === null => $unbounded,
            $offset === 0 => 'CURRENT ROW',
            $offset < 0 => -$offset . ' PRECEDING',
            default => $offset . ' FOLLOWING',
        };
    }

    /** A value computed in $owner, used in $q: lifted up, or referred to from below (correlation). */
    private function refElsewhere(Node $q, Node $owner, Field|WindowFunction $field): string
    {
        if ($q->isAncestorOrSelfOf($owner)) {
            $child = $this->childToward($q, $owner);

            return $this->perRow($child) ? $this->scalar($child, $field) : $this->column($child, $this->lift($child, $field));
        }

        $common = $this->commonAncestor($q, $owner);

        if ($common === $owner) {
            return $this->ref($owner, $field); // a correlated reference to an outer query
        }

        $branch = $this->childToward($common, $owner); // a sibling branch: lifted to the common ancestor

        return $this->perRow($branch) ? $this->scalar($branch, $field) : $this->column($branch, $this->lift($branch, $field));
    }

    private function refAggregate(Node $q, Aggregate $aggregate): string
    {
        $context = $this->find($q, $aggregate->context)
            ?? throw new PlacementException(PlacementError::SourceNotInQuery, 'An aggregate of a query that is not in the tree.');
        $context = $context->tally ?? $context;

        if ($context === $q || $context === $q->originalOf) {
            return $this->renderAggregate($q, $aggregate);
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
            $child = $this->childToward($q, $parent);

            return $this->perRow($child) ? $this->scalar($child, $aggregate) : $this->column($child, $this->lift($child, $aggregate));
        }

        if ($context->inline) {
            return $this->scalar($context, $aggregate);
        }

        if ($context->joinType === JoinType::Correlate) {
            $context->groupedForParent = true;
            $column = $this->column($context, $this->registerColumn($context, $aggregate, $this->ref($context, $aggregate)));

            return $aggregate instanceof Count ? 'COALESCE(' . $column . ', 0)' : $column;
        }

        if (Walk::aggregates($context->query())) {
            // The query groups by itself: the aggregate is a column of each of its rows, lifted as one.
            return $this->column($context, $this->lift($context, $aggregate));
        }

        // Joined normally, it multiplies the rows: the value comes from a grouped copy of it (C9).
        $copy = $this->copyFor($q, $context);
        $column = $this->column($copy, $this->registerColumn($copy, $aggregate, $this->ref($copy, $aggregate)));

        // Joined outer, a parent row without matches gets no group: its count is 0, not NULL.
        return $aggregate instanceof Count && $copy->joinType !== JoinType::Inner ? 'COALESCE(' . $column . ', 0)' : $column;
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

    /** value IN (SELECT one column …): the query's own single column. */
    private function renderInQuery(Node $q, InQuery $in): string
    {
        $node = $this->find($q, $in->query) ?? throw new LogicException('IN of an unknown query.');

        $columns = $in->value instanceof RowValue ? $in->value->arguments->count() : 1;

        if (count($in->query->getSelect()) !== $columns) {
            throw new LogicException($columns === 1
                ? 'IN (subquery) needs a query that selects exactly one column.'
                : sprintf('A row of %d values is IN a query that selects as many columns, not %d.', $columns, count($in->query->getSelect())));
        }

        $value = $this->ref($q, $in->value);

        return ($in->value instanceof Operator ? '(' . $value . ')' : $value) . ' IN (' . $this->dialect->semijoin($this->renderQuery($node)) . ')';
    }

    /** A value from a subquery rendered inside the expression: (SELECT value FROM … WHERE …), one per row. */
    private function scalar(Node $child, Expression $value): string
    {
        if ($child->filter) {
            throw new PlacementException(PlacementError::ValueFromFilter, 'A value is taken from a subquery used only in EXISTS.');
        }

        $child = $this->onItsOwn($child);

        // More than one row is not guessed around: the database fails with "more than one row".
        $ownAggregate = $value instanceof Aggregate && ($value->context === $child->source || ($child->children[0] ?? null)?->tally === $child && $value->context === $child->children[0]->source);

        return '(' . $this->renderQuery($child, [$ownAggregate ? $this->renderAggregate($child, $value) : $this->ref($child, $value)]) . ')';
    }

    /**
     * FILTER (WHERE …) is PostgreSQL's; elsewhere the value is CASE WHEN … THEN value END inside the
     * aggregate, which skips the same rows (docs/functions.md).
     */
    private function renderAggregate(Node $q, Aggregate $aggregate): string
    {
        $filter = $aggregate->filter === null ? null : $this->ref($q, $aggregate->filter);
        $native = $filter !== null && $this->dialect->supportsAggregateFilter();
        $value = $aggregate->value === null ? null : $this->ref($q, $aggregate->value);

        if ($aggregate instanceof \EugeneErg\Preparer\Expression\Aggregate\RangeAgg) {
            $sql = $this->dialect->rangeAgg((string) $value, $aggregate->of, $native ? null : $filter);

            return $native ? $sql . ' FILTER (WHERE ' . $filter . ')' : $sql;
        }

        if ($aggregate instanceof \EugeneErg\Preparer\Expression\Aggregate\ArrayAgg) {
            // NULLs are elements: a row filtered out is not one, so the filter goes to the dialect as it is
            $root = $this->root ?? $this;
            $root->longConcat = true;
            $sql = $this->dialect->arrayAgg(
                ($aggregate->distinct ? 'DISTINCT ' : '') . (string) $value,
                array_map(fn (Order $o): string => $this->orderItem($q, $o), $aggregate->order),
                $aggregate->of,
                $native ? null : $filter,
            );

            return $native ? $sql . ' FILTER (WHERE ' . $filter . ')' : $sql;
        }

        if ($filter !== null && !$native) {
            $value = 'CASE WHEN ' . $filter . ' THEN ' . ($value ?? '1') . ' END';
        }

        $distinct = $aggregate->distinct ? 'DISTINCT ' : '';

        if ($aggregate instanceof StringAgg) {
            $root = $this->root ?? $this;
            $root->longConcat = true;
            $order = array_map(
                fn (Order $o): string => $this->orderItem($q, $o),
                $aggregate->order,
            );
            $sql = $this->dialect->stringAgg($distinct . (string) $value, $this->dialect->literal($aggregate->separator), $order);
        } else {
            $function = match (true) {
                $aggregate instanceof Count => 'COUNT',
                $aggregate instanceof Sum => 'SUM',
                $aggregate instanceof Avg => 'AVG',
                $aggregate instanceof Min => 'MIN',
                $aggregate instanceof Max => 'MAX',
                $aggregate instanceof StdDev => 'STDDEV_SAMP',
                $aggregate instanceof Variance => 'VAR_SAMP',
                $aggregate instanceof BoolAnd => $this->dialect->boolAggregate(true),
                $aggregate instanceof BoolOr => $this->dialect->boolAggregate(false),
                default => throw new LogicException('No rendering for ' . $aggregate::class),
            };
            $sql = $function . '(' . ($value === null ? '*' : $distinct . $value) . ')';
        }

        return $native ? $sql . ' FILTER (WHERE ' . $filter . ')' : $sql;
    }

    /** The alias under which $child exposes a value to its parent, lifting it if needed (П2). */
    private function lift(Node $child, Field|Aggregate|WindowFunction $value): string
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

        return $this->registerColumn($child, $value);
    }

    private function registerColumn(Node $child, Expression $expression, ?string $sql = null): string
    {
        if ($child->sharedWith !== null) {
            return $this->registerColumn($child->sharedWith, $expression); // the WITH body gives it to every reader
        }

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
            $sql ??= $this->ref($child, $expression);
            $child->columns[$identity] = ['c' . ++$child->columnCounter, $sql];
        }

        return $child->columns[$identity][0];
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

    private function refUnionField(Node $union, Field $field): string
    {
        /** @var Union $source */
        $source = $union->source;

        if ($source->getOperator() !== SetOperator::Union) {
            return $this->column($union, $field->name); // every column is there; Union::field() checked the name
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
        $column = $this->column($union, $field->name);

        if ($field->part === null) {
            return $column;
        }

        $union->unionKey = true;

        return sprintf('CASE WHEN %s = %d THEN %s END', $this->column($union, 'k'), $field->part, $column);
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
            if ($this->nondeterministic($context->query()->getOrigin() ?? $context->query())) {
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

    // ---------------------------------------------------------------- attaching subqueries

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
        return array_merge($node->within === null ? [] : [$node->within], ...array_map($this->withins(...), $node->children));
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

    /**
     * "JOIN … ON …" for a child that is not first; registers its keys. Body is rendered later.
     *
     * @return array{string, string} [keyword, " ON …" or ""]
     */
    private function joinClause(Node $q, Node $child): array
    {
        $on = [];

        if ($child->on !== null) {
            $on[] = $this->condition($q, $child->on);
        }

        if ($child->kind === PlacementKind::Decorrelated) {
            foreach ($child->keys as [$inner, $outer, $innerLeft]) {
                $innerSql = $this->column($child, $this->registerColumn($child, $inner));
                $outerSql = $this->ref($q, $outer);
                $on[] = $innerLeft ? "$innerSql = $outerSql" : "$outerSql = $innerSql";
            }
        }

        $lateral = $child->kind === PlacementKind::Lateral;
        $keyword = match ($child->joinType) {
            JoinType::Inner => $on === [] && !$lateral ? 'CROSS JOIN' : 'INNER JOIN',
            JoinType::Left, JoinType::Correlate => 'LEFT JOIN',
            JoinType::Right => 'RIGHT JOIN',
            JoinType::Full => 'FULL JOIN',
        };

        if (!$this->dialect->supportsJoin($child->joinType)) {
            throw new PlacementException(PlacementError::JoinTypeNotSupported, sprintf('%s JOIN.', strtoupper($child->joinType->value)));
        }

        if ($lateral && (!$this->dialect->supportsLateral() || in_array($child->joinType, [JoinType::Right, JoinType::Full], true))) {
            throw new PlacementException(PlacementError::LateralNotSupported, 'The subquery has to be LATERAL here.');
        }

        if ($lateral) {
            $keyword .= ' LATERAL';
        }

        $condition = $keyword === 'CROSS JOIN' ? '' : ' ON ' . ($on === [] ? 'TRUE' : $this->allOf($on));

        return [$keyword, $condition];
    }

    // ---------------------------------------------------------------- rendering

    /**
     * @param list<string>|null $override the select list to use instead of the query's own (EXISTS, scalar)
     * @param list<string> $whereOut receives the WHERE conditions (UPDATE / DELETE)
     * @param-out list<string> $whereOut
     */
    private function renderQuery(Node $q, ?array $override = null, array &$whereOut = []): string
    {
        $query = $q->query();
        $aggregates = Walk::aggregates($query) || $q->groupedForParent;

        // 1. select
        $select = [];
        $positions = [];

        if ($override !== null) {
            $select = $override;
        } elseif ($this->onlyAsked($q)) {
            $select = [];
        } elseif ($q->isUnionPart()) {
            $select = $this->unionPartColumns($q);
        } else {
            foreach ($query->getSelect() as $alias => $value) {
                if ($aggregates && !$q->groupedForParent && !$this->isGrouped($q, $value->expression)) {
                    throw new PlacementException(PlacementError::UngroupedNextToAggregate, sprintf('Column "%s".', $alias));
                }

                $select[] = $this->ref($q, $value->expression) . ' AS ' . $this->dialect->quote((string) $alias);

                // written twice, its constants would be other parameters and it another expression: GROUP BY 1, ORDER BY 1;
                // MySQL also reads DISTINCT … ORDER BY by the names and numbers of the list only
                if ($value->expression instanceof FunctionCall && ($query->distinct || self::hasConstant($value->expression))) {
                    $positions[(string) $value->expression->identity()] ??= [count($select), (string) $alias];
                }
            }
        }

        // 2–3 read the rows before grouping: no grouping-set mask
        $maskRoot = $this->root ?? $this;
        $maskRoot->unmasked[spl_object_id($q)] = true;

        // 2. from: order, attach, register keys
        foreach ($q->children as $child) {
            if ($child->joinType === JoinType::Correlate && $child->columns === [] && !$child->read && !$child->groupedForParent) {
                $child->inline = true; // only scalar values were taken from it: no join needed
            }
        }

        $children = $this->order($q);
        $joins = [];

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

                $joins[spl_object_id($child)] = $this->joinClause($q, $child);
            }
        }

        // 3. where / having
        $where = [];
        $having = [];
        // The ON of whatever stands first in FROM is a WHERE condition; the others stay in their JOIN.
        $conditions = isset($children[0]) && $children[0]->on !== null ? Walk::conjuncts($children[0]->on) : [];

        foreach ($query->getWhere() as $condition) {
            array_push($conditions, ...Walk::conjuncts($condition->expression));
        }

        array_push($conditions, ...($q->within === null ? [] : Walk::conjuncts($q->within)));

        $notHere = [...$conditions, ...array_map(static fn ($v): Expression => $v->expression, [...$query->getGroupBy(), ...$query->getHaving()])];

        foreach ($notHere as $expression) {
            if (Walk::windowsOf($expression, $query)) {
                throw new PlacementException(
                    PlacementError::WindowInFilter,
                    'A window function of this query in its own WHERE, ON, GROUP BY or HAVING.',
                );
            }
        }

        foreach ($conditions as $condition) {
            if (isset($q->consumed[(string) $condition->identity()])) {
                continue;
            }

            if (Walk::countsOf($condition, $query)) {
                $having[] = $this->condition($q, $condition);
            } else {
                $where[] = $this->condition($q, $condition);
            }
        }

        unset($maskRoot->unmasked[spl_object_id($q)]);

        // 4. group by
        $grouping = $query->getGrouping();
        $groupBy = $grouping === null ? array_map(
            fn ($g): string => (string) ($positions[(string) $g->expression->identity()][0] ?? $this->ref($q, $g->expression)),
            $query->getGroupBy(),
        ) : [];
        $keys = [];

        if ($q->groupedForParent || ($q->joinType === JoinType::Correlate && $q->kind === PlacementKind::Decorrelated)) {
            foreach ($q->keys as [$inner]) {
                $keys[] = $this->ref($q, $inner);
            }
        }

        $mask = $this->groupingMask($q);

        if ($mask !== null) {
            // k, then every grouped value (masked by ref) and the keys, which are in every set
            $groupBy = [$mask[0], ...array_map(fn ($g): string => $this->ref($q, $g->expression), $query->getGroupBy()), ...$keys];
        } elseif ($grouping !== null) {
            $groupBy = [$this->groupingClause($q, $grouping[0], $grouping[1], $keys)];
        } else {
            array_push($groupBy, ...$keys);
        }

        // 5. having, order by
        foreach ($query->getHaving() as $condition) {
            $having[] = $this->condition($q, $condition->expression);
        }

        // grouped by its keys, its rows have no order of their own
        $orderBy = $this->onlyAsked($q) ? [] : array_map(
            fn (Order $o): string => $this->orderItem($q, $o, $positions, $aggregates),
            $query->getOrderBy(),
        );

        // 6. bodies of subqueries: dependents first, so they can still ask their providers for values
        $bodies = [];

        foreach (array_reverse($children) as $child) {
            $bodies[spl_object_id($child)] = $this->renderSource($child);
        }

        // 7. lifted columns are final now
        if ($override === null) {
            foreach ($q->columns as [$alias, $sql]) {
                $select[] = $sql . ' AS ' . $this->dialect->quote($alias);
            }
        }

        $whereOut = $where;

        $first = $query->getDistinctOn() === [] ? null : $query->orderOfFirst();
        $numbered = $first !== null && !$this->dialect->supportsDistinctOn();
        $distinct = $query->distinct ? 'DISTINCT ' : '';

        if ($first !== null && !$numbered) {
            $distinct = 'DISTINCT ON (' . implode(', ', array_map(
                fn (AbstractType $v): string => (string) ($positions[(string) $v->expression->identity()][0] ?? $this->ref($q, $v->expression)),
                $query->getDistinctOn(),
            )) . ') ';
        }

        if ($numbered) {
            [$select, $around] = $this->numbered($q, $select, $first, $aggregates);
            $orderBy = [];
        }

        $sql = 'SELECT ' . $distinct . ($select === [] ? '1' : implode(', ', $select));

        foreach ($children as $i => $child) {
            $item = $bodies[spl_object_id($child)];
            $sql .= $i === 0 ? ' FROM ' . $item : ' ' . $joins[spl_object_id($child)][0] . ' ' . $item . $joins[spl_object_id($child)][1];
        }

        if ($mask !== null) {
            $sql .= ' CROSS JOIN (' . implode(' UNION ALL ', array_map(
                static fn (int $k): string => 'SELECT ' . $k . ($k === 1 ? ' AS k' : ''),
                range(1, $mask[2]),
            )) . ') AS ' . explode('.', $mask[0])[0];
        }

        $sql .= $where === [] ? '' : ' WHERE ' . $this->allOf($where);
        $sql .= $groupBy === [] ? '' : ' GROUP BY ' . implode(', ', $groupBy);
        $sql .= $grouping !== null && $mask === null && $grouping[0] === 'ROLLUP' && !$this->dialect->supportsGroupingSets() ? ' WITH ROLLUP' : '';
        $sql .= $having === [] ? '' : ' HAVING ' . $this->allOf($having);
        $sql .= $orderBy === [] ? '' : ' ORDER BY ' . implode(', ', $orderBy);

        if ($numbered) {
            return $around[0] . '(' . $sql . ')' . $around[1] . $this->dialect->limitOffset($query->limit, $query->offset);
        }

        $sql .= $this->dialect->limitOffset($query->limit, $query->offset);

        if ($query->getLock() !== null && $override === null) {
            $sql .= $this->lockClause($q, ...$query->getLock());
        }

        return $sql;
    }

    /**
     * CUBE, GROUPING SETS (and ROLLUP under join keys) where the database has only WITH ROLLUP: each row is
     * read once per set — CROSS JOIN (1, 2, …) AS k — and grouped by k and the values, a value outside set
     * k being NULL. The rows are read once, so randomness in them cannot differ between sets.
     *
     * @return array{string, array<string, list<int>>, int}|null
     */
    private function groupingMask(Node $q): ?array
    {
        $root = $this->root ?? $this;
        $id = spl_object_id($q);

        if (!array_key_exists($id, $root->groupingMasks)) {
            $root->groupingMasks[$id] = false;
            $grouping = $q->source instanceof SelectQuery ? $q->query()->getGrouping() : null;
            $keyed = $q->groupedForParent || ($q->joinType === JoinType::Correlate && $q->kind === PlacementKind::Decorrelated);

            if ($grouping !== null && !$this->dialect->supportsGroupingSets() && ($grouping[0] !== 'ROLLUP' || $keyed)) {
                $values = $grouping[1][0] ?? [];
                $sets = match ($grouping[0]) {
                    'ROLLUP' => array_map(static fn (int $n): array => array_slice($values, 0, $n), range(count($values), 0)),
                    'CUBE' => self::subsets($values),
                    default => $grouping[1],
                };
                $lacking = [];

                foreach ($sets as $i => $set) {
                    $in = array_map(static fn ($v): string => (string) $v->expression->identity(), $set);

                    foreach ($q->query()->getGroupBy() as $value) {
                        $identity = (string) $value->expression->identity();
                        $lacking[$identity] ??= [];

                        if (!in_array($identity, $in, true)) {
                            $lacking[$identity][] = $i + 1;
                        }
                    }
                }

                $number = count(array_filter($root->groupingMasks)) + 1; // deterministic: gs1, gs2…
                $root->groupingMasks[$id] = [$this->dialect->quote('gs' . $number) . '.' . $this->dialect->quote('k'), $lacking, count($sets)];
            }
        }

        return $root->groupingMasks[$id] === false ? null : $root->groupingMasks[$id];
    }

    /**
     * @param list<\EugeneErg\Preparer\Type\AbstractType> $values
     * @return list<list<\EugeneErg\Preparer\Type\AbstractType>> every subset, the whole first and () last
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

    /** A range or multirange built of values, of these ends: its ranges too; anything else as it is. */
    private static function rangeInto(Expression $value, \EugeneErg\Preparer\Expression\RangeOf $of): Expression
    {
        if (!$value instanceof \EugeneErg\Preparer\Expression\Function\RangeCall || !in_array($value->fn, [Func::RangeMake, Func::RangeEmpty, Func::MultiMake], true)
            || $value->of->multi !== $of->multi) {
            return $value;
        }

        $bounds = explode('|', (string) $value->option)[1] ?? null;

        return new \EugeneErg\Preparer\Expression\Function\RangeCall($value->fn, $of, $of->option() . ($bounds === null ? '' : '|' . $bounds), ...array_map(
            static fn (Expression $e): Expression => match (true) {
                $value->fn === Func::MultiMake => self::rangeInto($e, $of->multi(false)),
                $e instanceof Literal && $of->element->timeZone => $e->asMoment(),
                default => $e,
            },
            $value->arguments->toArray(),
        ));
    }

    /** A value written into $column: wrapped where the dialect keeps that type in another form. */
    private function into(Table $table, string $column, Expression $value): Expression
    {
        if ($value instanceof \EugeneErg\Preparer\Expression\DefaultValue) {
            return $value;
        }

        $definition = $table->getColumns()[$column] ?? null;
        $type = $definition?->type;

        if ($definition?->generated !== null) {
            throw new \InvalidArgumentException(sprintf('"%s" is a generated column: the database computes it, nothing is written into it (docs/ddl.md).', $column));
        }

        // the type said by hand, for a table that is not described: Column::point()->value(…)
        if ($value instanceof TypedValue) {
            $type = $table->typeOf($column, $value->column);
            $value = $value->arguments->toArray()[0];
        } elseif (($type === null || $type->sqlType() === SqlType::Unknown) && $value instanceof Call && in_array($value->fn, [Func::PointValue, Func::PlaneValue], true)) {
            throw new PlacementException(PlacementError::TypeUnknown, sprintf(
                'A figure is written into "%s", a column of unknown type (in set() — Column::point()->value(…)).',
                $column,
            ));
        }

        if (($type === null || $type->sqlType() === SqlType::Unknown) && self::isDate($value)) {
            throw self::dateOfUnknown($column, 'written into', 'Column::timestampTz()->value($date) or Column::timestamp()->value($date)');
        }

        $of = $type === null ? null : \EugeneErg\Preparer\Expression\ArrayOf::ofColumn($type);

        // a date into a column with a time zone: the same moment, its offset kept (docs/functions.md)
        if ($value instanceof Literal && $type !== null && \EugeneErg\Preparer\Expression\Moment::of(new ColumnValue($type, $value))) {
            $value = $value->asMoment();
        }

        // an array of PHP values takes the column's element type: numbers into decimals stay exact
        if ($of !== null && $value instanceof \EugeneErg\Preparer\Expression\Function\ArrayValue) {
            $value = $value->retyped($of);
        }

        // a range or multirange built of values takes the column's ends: decimals of its scale, int4range's integers
        if ($type !== null && in_array($type->kind, [TypeKind::Range, TypeKind::MultiRange], true) && $type->element !== null) {
            $value = self::rangeInto($value, new \EugeneErg\Preparer\Expression\RangeOf($type->element, $type->kind === TypeKind::MultiRange));
        }

        // a set's values as text ('a,c') or a list (['a', 'c']) into a set column: its bits (docs/set.md)
        if ($type !== null && $type->kind === TypeKind::Set && $value->sqlType() !== SqlType::Set) {
            $setOf = new \EugeneErg\Preparer\Expression\SetOf($type->values);
            $value = match (true) {
                $value instanceof Literal && $value->value === null => $value,
                $value instanceof Literal && is_string($value->value) => \EugeneErg\Preparer\Type\SetType::value($setOf, $value->value)->expression,
                $value instanceof \EugeneErg\Preparer\Expression\Function\ArrayValue => \EugeneErg\Preparer\Type\SetType::value($setOf, array_map(
                    static fn (Expression $e): string => $e instanceof Literal && is_string($e->value) ? $e->value : throw new \InvalidArgumentException('A set is written as its values: a list of strings (docs/set.md).'),
                    $value->arguments->toArray(),
                ))->expression,
                default => throw new \InvalidArgumentException('A set is written as its values: text, a list, or a set (docs/set.md).'),
            };
        }

        // a JSON text into a JSON column: as JSON, its numbers as written (docs/functions.md, JSON numbers)
        if ($value instanceof Literal && is_string($value->value) && $type !== null && $type->kind === TypeKind::Json && !$type->verbatim) {
            $value = new Call(Func::Cast, SqlType::Json, SqlType::Json->value, $value);
        }

        // a figure into a column of points of a plane, or such a point into another: converted (docs/geometry.md)
        if ($type !== null && $type->sqlType()->isFigure()) {
            $value = \EugeneErg\Preparer\Type\GeometryType::into($type, $value);
        }

        // a matrix into an array of arrays of the standard, or such an array into a matrix: converted
        $from = \EugeneErg\Preparer\Expression\ArrayOf::of($value);

        if ($of !== null && $from !== null && $of->nested() && $from->nested() && $of->matrix !== $from->matrix) {
            $value = new \EugeneErg\Preparer\Expression\Function\ArrayCall(Func::ArrayCast, $of, $from->option() . '|' . $of->option(), $value);
        }

        return $type === null || $this->dialect->writeColumn($type, '') === '' ? $value : new ColumnValue($type, $value);
    }

    /** What a value sorts by: an enum column in its list's order in every dialect (docs/ddl.md). */
    /** A sort key with its direction and where its NULLs go, as each dialect can say it. */
    /**
     * DISTINCT ON where the dialect has none: the rows numbered within each, the first ones read. The order of the
     * result goes along as columns.
     *
     * @param list<string> $select
     * @param list<Order> $first
     * @return array{list<string>, array{string, string}} the list inside, and what stands before and after the query
     */
    private function numbered(Node $q, array $select, array $first, bool $grouped): array
    {
        $around = $this->dialect->quote($this->nextAlias());
        $mark = $around[0]; // the dialect's quote
        $names = [];

        foreach ($select as $i => $sql) {
            // the values of EXISTS and of a scalar subquery have no names
            if (preg_match("/ AS ($mark(?:[^$mark]|$mark$mark)+$mark)\$/D", $sql, $name) !== 1) {
                $name = [1 => $this->dialect->quote('v' . $i)];
                $select[$i] = $sql . ' AS ' . $name[1];
            }

            $names[] = $around . '.' . $name[1] . ' AS ' . $name[1];
        }

        $order = [];

        foreach ($q->query()->getOrderBy() as $i => $by) {
            $key = $this->dialect->quote('__o' . ($i + 1));
            $select[] = $this->sortKey($q, $by->value) . ' AS ' . $key;
            $order[] = $this->dialect->orderItem($around . '.' . $key, $by->descending, $by->nulls(), true);
        }

        $over = 'PARTITION BY ' . implode(', ', array_map(fn (AbstractType $v): string => $this->ref($q, $v->expression), $q->query()->getDistinctOn()))
            . ($first === [] ? '' : ' ORDER BY ' . implode(', ', array_map(fn (Order $o): string => $this->orderItem($q, $o, grouped: $grouped), $first)));
        $number = $this->dialect->quote('__n');
        $select[] = 'ROW_NUMBER() OVER (' . $over . ') AS ' . $number;

        return [$select, [
            'SELECT ' . ($names === [] ? '1' : implode(', ', $names)) . ' FROM ',
            ' AS ' . $around . ' WHERE ' . $around . '.' . $number . ' = 1' . ($order === [] ? '' : ' ORDER BY ' . implode(', ', $order)),
        ]];
    }

    private static function hasConstant(Expression $expression): bool
    {
        return $expression instanceof Literal || $expression instanceof Param
            || $expression instanceof FunctionCall && $expression->arguments->any(self::hasConstant(...));
    }

    /**
     * @param array<string, array{int, string}> $positions values of the select list to be named by their number
     * @param bool $grouped of the groups of $q, not of its rows
     */
    private function orderItem(Node $q, Order $order, array $positions = [], bool $grouped = false): string
    {
        $value = $order->value;
        $column = $value instanceof Field && $value->source instanceof Table ? ($value->source->getColumns()[$value->name] ?? null) : null;
        // what has no NULLs needs nothing for them: a NOT NULL column, a value, random(), COUNT
        $nullable = !($column !== null && !$column->nullable) && !($value instanceof Literal && $value->value !== null)
            && !$value instanceof Random && !$value instanceof Count;

        $plain = in_array($value->sqlType(), [SqlType::Integer, SqlType::Numeric, SqlType::Float, SqlType::String, SqlType::Boolean, SqlType::DateTime, SqlType::Unknown], true);
        $position = $plain ? $positions[(string) $value->identity()] ?? null : null;
        $test = null;

        // MySQL knows a grouped expression by itself, not inside x IS NULL
        if ($plain && $value instanceof FunctionCall && $grouped && !Walk::countsOf($value, $q->query()) && Walk::subqueries($value) === []) {
            $test = 'ANY_VALUE(' . $this->ref($q, $value) . ')';
        } elseif ($position !== null) {
            $test = $q->query()->distinct ? $this->dialect->quote($position[1]) : $this->ref($q, $value);
        }

        return $this->dialect->orderItem($position === null ? $this->sortKey($q, $value) : (string) $position[0], $order->descending, $order->nulls(), $nullable, $test);
    }

    private function sortKey(Node $q, Expression $value): string
    {
        $type = $value instanceof Field ? $value->columnType() : null;

        $of = \EugeneErg\Preparer\Expression\ArrayOf::of($value);

        return match (true) {
            $type !== null && $type->kind === TypeKind::Enum => $this->dialect->enumSort($this->ref($q, $value), $type->values),
            // an array of enums: by the positions of its elements in the list, as an enum sorts
            $type !== null && $type->kind === TypeKind::Array && $type->element?->kind === TypeKind::Enum => $this->dialect->arraySort(
                $this->dialect->enumPositions($this->ref($q, $value), $type->element->values),
                new \EugeneErg\Preparer\Expression\ArrayOf(ColumnType::bigInt()),
            ),
            // an array: by its elements, a NULL one greater than any value (docs/arrays.md)
            $of !== null => $this->arraySortKey($q, $value, $of),
            ($range = \EugeneErg\Preparer\Expression\RangeOf::of($value)) !== null => $this->dialect->rangeSort($this->ref($q, $value), $range),
            $value->sqlType() === SqlType::Inet => $this->dialect->inetSort($this->ref($q, $value)),
            $value->sqlType() === SqlType::Set => $this->dialect->setSort($this->ref($q, $value)),
            // PostGIS orders figures by their boxes, MySQL by their bytes: no order of ours (docs/geometry.md)
            $value->sqlType()->isFigure() => throw new PlacementException(PlacementError::FeatureNotSupported, 'Figures have no order: sort by a measure of them, ST_X or ST_Area (docs/geometry.md).'),
            default => $this->ref($q, $value),
        };
    }

    private function arraySortKey(Node $q, Expression $value, \EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        $root = $this->root ?? $this;
        $root->longConcat = true; // a key made of every element

        return $this->dialect->arraySort($this->ref($q, $value), $of);
    }

    /** @param list<Source> $of */
    private function lockClause(Node $q, LockMode $mode, LockWait $wait, array $of): string
    {
        if (!$this->dialect->supportsLock($mode, $wait)) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('FOR %s %s.', $mode->value, $wait->value));
        }

        $aliases = array_map(function (Source $source) use ($q): string {
            $node = $this->find($q, $source);

            return $node !== null && $node->parent === $q
                ? $this->dialect->quote((string) $node->alias)
                : throw new PlacementException(PlacementError::SourceNotInQuery, 'FOR … OF takes sources of the locking query\'s own from().');
        }, $of);

        return ' FOR ' . $mode->value
            . ($aliases === [] ? '' : ' OF ' . implode(', ', $aliases))
            . ($wait === LockWait::Wait ? '' : ' ' . $wait->value);
    }

    /**
     * ROLLUP (…), CUBE (…), GROUPING SETS (…) in PostgreSQL; MySQL has only … WITH ROLLUP, which rolls up
     * every column it groups by — so not with keys a parent joins on, and no CUBE or GROUPING SETS (E15).
     *
     * @param list<list<\EugeneErg\Preparer\Type\AbstractType>> $sets
     * @param list<string> $keys
     */
    private function groupingClause(Node $q, string $mode, array $sets, array $keys): string
    {
        $list = fn (array $set): string => implode(', ', array_map(fn ($v): string => $this->ref($q, $v->expression), $set));

        if ($this->dialect->supportsGroupingSets()) {
            $clause = $mode === 'GROUPING SETS'
                ? 'GROUPING SETS (' . implode(', ', array_map(static fn (array $set): string => '(' . $list($set) . ')', $sets)) . ')'
                : $mode . ' (' . $list($sets[0]) . ')';

            return implode(', ', [...$keys, $clause]);
        }

        if ($mode !== 'ROLLUP' || $keys !== []) {
            throw new PlacementException(PlacementError::FeatureNotSupported, $mode === 'ROLLUP'
                ? 'ROLLUP in a subquery joined on keys: MySQL would roll the keys up too.'
                : $mode . ': MySQL has only WITH ROLLUP.');
        }

        return $list($sets[0]); // … WITH ROLLUP is added after the list
    }

    /** @return list<string> */
    private function unionPartColumns(Node $part): array
    {
        $union = $part->parent ?? throw new LogicException('A part without a union.');
        $number = array_search($part, $union->children, true) + 1;
        $select = $part->query()->getSelect();
        $columns = $union->unionKey ? [$number . ' AS ' . $this->dialect->quote('k')] : [];

        foreach ($union->unionColumns as $name => $type) {
            $columns[] = (isset($select[$name]) ? $this->ref($part, $select[$name]->expression) : 'CAST(NULL AS ' . $this->dialect->castType($type) . ')')
                . ' AS ' . $this->dialect->quote($name);
        }

        return $columns;
    }

    /** A part with an order or a limit of its own is in brackets: without them it would be the whole's. */
    private static function part(Node $part, string $sql): string
    {
        $query = $part->query();

        return $query->limit !== null || $query->offset !== 0 || $query->getOrderBy() !== [] || $query->getDistinctOn() !== [] ? '(' . $sql . ')' : $sql;
    }

    private function renderSource(Node $node): string
    {
        $source = $node->source;
        $alias = ' AS ' . $this->dialect->quote((string) $node->alias);

        return match (true) {
            $source instanceof Table, $source instanceof View => $this->table($source) . $alias,
            $source instanceof \EugeneErg\Preparer\Source\Unnest && $source->ranges !== null => $this->dialect->unnestRanges(
                $this->ref($node->parent ?? throw new LogicException('UNNEST at the root.'), $source->arrays[0]),
                $this->dialect->quote((string) $node->alias),
                $this->dialect->quote($source->names[0]),
                $this->dialect->quote($source->names[1]),
            ),
            $source instanceof \EugeneErg\Preparer\Source\Unnest => $this->dialect->unnest(
                array_map(fn (Expression $a): string => $this->ref($node->parent ?? throw new LogicException('UNNEST at the root.'), $a), $source->arrays),
                $source->of,
                $this->dialect->quote((string) $node->alias),
                array_map(fn (string $name): string => $this->dialect->quote($name), array_slice($source->names, 0, -1)),
                $this->dialect->quote($source->names[count($source->names) - 1]),
            ),
            $source instanceof Recursive => $this->dialect->quote($this->recursiveName($source)) . $alias,

            $source instanceof Values => (static fn (array $v): string => $v[0] . $alias . $v[1])($this->renderValues($source)),
            $source instanceof Union && $source->getOperator() !== SetOperator::Union => '(' . $this->renderCompared($node, $source) . ')' . $alias,
            $source instanceof Union => '(' . implode(
                $source->distinct ? ' UNION ' : ' UNION ALL ',
                array_map(fn (Node $part): string => self::part($part, $this->renderQuery($part)), $node->children),
            ) . ')' . $alias,
            $source instanceof SelectQuery && $node->sharedWith !== null => $this->dialect->quote($this->withEntry(
                spl_object_id($node->sharedWith),
                null,
                array_map('strval', array_keys($source->getSelect())),
                $node->sharedWith,
                $node->sharedWith->once,
            )) . $alias,
            $source instanceof SelectQuery => '(' . $this->renderQuery($node) . ')' . $alias,
            default => throw new LogicException('Unknown source ' . $source::class),
        };
    }

    /**
     * INTERSECT / EXCEPT: every part selects the columns in the first part's order. Where the dialect
     * lacks the operator (MySQL before 8.0.31), the DISTINCT form is written with [NOT] EXISTS and
     * NULL-safe equality, which means the same; the ALL form has no such equivalent (E15).
     */
    private function renderCompared(Node $node, Union $union): string
    {
        $columns = $union->getColumns();
        $parts = [];

        foreach ($node->children as $part) {
            $select = $part->query()->getSelect();
            $parts[] = self::part($part, $this->renderQuery($part, array_map(
                fn (string $c): string => $this->ref($part, $select[$c]->expression) . ' AS ' . $this->dialect->quote($c),
                $columns,
            )));
        }

        $operator = $union->getOperator();

        if ($this->dialect->supportsSetOperator($operator)) {
            return implode(' ' . $operator->value . ($union->distinct ? ' ' : ' ALL '), $parts);
        }

        if (!$union->distinct) {
            throw new PlacementException(PlacementError::FeatureNotSupported, $operator->value . ' ALL.');
        }

        $first = $this->dialect->quote($this->nextAlias());
        $conditions = [];

        foreach (array_slice($parts, 1) as $part) {
            $other = $this->dialect->quote($this->nextAlias());
            $same = array_map(
                fn (string $c): string => $this->dialect->nullSafeEquals(
                    $first . '.' . $this->dialect->quote($c),
                    $other . '.' . $this->dialect->quote($c),
                ),
                $columns,
            );
            $conditions[] = ($operator === SetOperator::Except ? 'NOT ' : '')
                . 'EXISTS (SELECT 1 FROM (' . $part . ') AS ' . $other . ' WHERE ' . implode(' AND ', $same) . ')';
        }

        return 'SELECT DISTINCT ' . implode(', ', array_map(
            fn (string $c): string => $first . '.' . $this->dialect->quote($c) . ' AS ' . $this->dialect->quote($c),
            $columns,
        )) . ' FROM (' . $parts[0] . ') AS ' . $first . ' WHERE ' . implode(' AND ', $conditions);
    }

    /** @return array{string, string} */
    private function renderValues(Values $values): array
    {
        $rows = [];

        foreach ($values->rows as $i => $row) {
            $cells = [];

            foreach ($row as $value) {
                // a date, an interval: a value of its type, as anywhere else
                $value = $value instanceof \DateTimeInterface || $value instanceof \DateInterval ? AbstractType::of(new Literal($value)) : $value;
                $sql = $value instanceof AbstractType ? $this->cell($value) : $this->param($value);
                $type = match (true) {
                    $value instanceof AbstractType => $value->expression->sqlType(),
                    $value === null => SqlType::String,
                    default => SqlType::ofValue($value),
                };
                $cast = match (true) {
                    $type === SqlType::Array && $value instanceof AbstractType => $this->dialect->arrayType(\EugeneErg\Preparer\Expression\ArrayOf::of($value->expression) ?? throw new LogicException('An array of unknown elements in Values.')),
                    default => $type === SqlType::Unknown ? null : $this->dialect->castType($type),
                };
                $cells[] = $i === 0 && $cast !== null ? 'CAST(' . $sql . ' AS ' . $cast . ')' : $sql;
            }

            $rows[] = $cells;
        }

        return $this->dialect->values($rows, $values->columns);
    }

    /** An expression in a VALUES row: it reads no source, the row has none. */
    private function cell(AbstractType $value): string
    {
        if (Walk::sources($value->expression) !== []) {
            throw new PlacementException(PlacementError::SourceNotInQuery, 'A cell of Values reads no source: a constant, a parameter or a function of them.');
        }

        return $this->ref($this->tree(new SelectQuery()), $value->expression);
    }

    /** @return non-empty-list<string> the arguments of a search, written */
    private function refs(Node $q, FunctionCall $call): array
    {
        $texts = array_map(fn (Expression $t): string => $this->ref($q, $t), $call->arguments->toArray());

        return $texts !== [] ? $texts : throw new LogicException('A search without text.');
    }

    /** A date of PHP next to a column of unknown type: with a zone it is a moment, without — the time on its clock. */
    private function checkDates(FunctionCall $call): void
    {
        $unknown = null;
        $date = false;

        foreach ($call->arguments->toArray() as $argument) {
            if ($argument instanceof Field && $argument->source instanceof Table && $argument->type === SqlType::Unknown) {
                $unknown = $argument;
            }

            $date = $date || self::isDate($argument);
        }

        if ($unknown !== null && $date) {
            throw self::dateOfUnknown($unknown->name, 'compared with', "\$table->column('$unknown->name', Column::timestampTz()) or Column::timestamp()");
        }
    }

    private static function isDate(Expression $value): bool
    {
        return $value instanceof Literal && $value->instant !== null && !$value->moment;
    }

    private static function dateOfUnknown(string $column, string $how, string $say): PlacementException
    {
        return new PlacementException(PlacementError::TypeUnknown, sprintf(
            'A date is %s "%s", a column of unknown type: with a time zone it takes the moment, without — the time on the clock; say which: %s.',
            $how,
            $column,
            $say,
        ));
    }

    /** A number of PHP that is not a whole one (or does not fit one), or a parameter said to be such. */
    private static function isFraction(Expression $value): bool
    {
        return in_array($value->sqlType(), [SqlType::Integer, SqlType::Numeric, SqlType::Float], true) && match (true) {
            $value instanceof Param => $value->sqlType() !== SqlType::Integer,
            $value instanceof Literal => $value->value !== null && !is_int($value->value) && preg_match('/^-?\d{1,18}$/', (string) $value->value) !== 1,
            default => false,
        };
    }

    private static function valueOf(Expression $value): int|float|string|null
    {
        return $value instanceof Literal && !is_bool($value->value) ? $value->value : null;
    }

    /** A column known to hold fractions: a number next to it is read as its type already. */
    private static function isFractionColumn(Expression $value): bool
    {
        return $value instanceof Field && in_array($value->columnType()?->sqlType(), [SqlType::Numeric, SqlType::Float], true);
    }

    private function renderFunction(Node $q, FunctionCall $call): string
    {
        if ($call instanceof RowValue) {
            return '(' . implode(', ', array_map(fn (Expression $e): string => $this->ref($q, $e), $call->arguments->toArray())) . ')';
        }

        if ($call instanceof RowOrder) {
            // MySQL reads no index by (a, b) > (x, y); taken apart, it does. A random value cannot be written twice.
            if (!$this->dialect->ordersRows() && !$this->volatile($call)) {
                return $this->ref($q, $call->apart());
            }

            $sides = [[], []];

            foreach ($call->pairs() as $pair) {
                [$sides[0][], $sides[1][]] = $pair->arguments->toArray();
                $this->checkDates($pair);
            }

            [$left, $right] = array_map(fn (array $side): string => '(' . implode(', ', array_map(fn (Expression $e): string => self::isFraction($e)
                ? $this->dialect->constant($this->ref($q, $e), SqlType::Numeric, self::valueOf($e))
                : $this->ref($q, $e), $side)) . ')', $sides);

            return $left . ' ' . $call->operator() . ' ' . $right;
        }

        $first = $call->arguments->toArray()[0] ?? null;
        $text = $first instanceof Literal && is_string($first->value) ? $first->value : null;

        if ($call instanceof Operator || $call instanceof In || $call instanceof Call && in_array($call->fn, [Func::Same, Func::Nullif], true)) {
            $this->checkDates($call);
        }

        if ($call instanceof TypedValue) {
            throw new LogicException('Column::…->value(…) is a value to write: it stands alone in set() of INSERT or UPDATE. In conditions the column says its type: $table->column(\'at\', Column::point()).');
        }

        if ($call instanceof ColumnValue) {
            return $this->dialect->writeColumn($call->column, $this->ref($q, $call->arguments->toArray()[0]));
        }

        // full-text search (docs/search.md): the text as the dialect searches it, the search as parameters
        // a tsvector: its words searched as they are, in the language it was made in (docs/search.md)
        if (($call instanceof \EugeneErg\Preparer\Expression\Function\TextMatch || $call instanceof \EugeneErg\Preparer\Expression\Function\TextScore)
            && $first !== null && $first->sqlType() === SqlType::TextVector) {
            if ($call->arguments->count() > 1) {
                throw new LogicException('A text vector is searched alone: its words are already those of its columns (docs/search.md).');
            }

            $made = $first instanceof Field ? $first->columnType()?->language : null;

            if ($made !== null && $made !== $call->search->language) {
                throw new LogicException(sprintf('The text vector %s is made in \'%s\', the search is in \'%s\': it would miss word forms (docs/search.md).', $first->name, $made, $call->search->language));
            }

            if ($call instanceof \EugeneErg\Preparer\Expression\Function\TextScore && $call->measure === 'occurrences') {
                throw new LogicException('occurrences() counts words in the text: a text vector has no text (docs/search.md).');
            }

            return $this->dialect->vectorSearch($this->ref($q, $first), $call->search, fn (string $value): string => $this->param($value), $call instanceof \EugeneErg\Preparer\Expression\Function\TextScore);
        }

        if ($call instanceof \EugeneErg\Preparer\Expression\Function\TextMatch) {
            $root = $this->root ?? $this;
            $root->searches = true;

            $texts = $call->arguments->toArray();

            return $this->dialect->textMatch(
                $this->refs($q, $call),
                $call->search,
                fn (string $value): string => $this->param($value),
                array_filter($texts, static fn (Expression $t): bool => !$t instanceof Field) === [],
            );
        }

        if ($call instanceof \EugeneErg\Preparer\Expression\Function\TextScore) {
            return $this->dialect->textScore(
                $this->refs($q, $call),
                $call->search,
                fn (string $value): string => $this->param($value),
                $call->measure,
            );
        }

        if ($call instanceof \EugeneErg\Preparer\Expression\Function\TextVector || $call instanceof \EugeneErg\Preparer\Expression\Function\TextQuery) {
            throw new LogicException("to_tsvector('simple', text) and websearch_to_tsquery('simple', '…') go on the two sides of @@ (docs/search.md).");
        }

        // a JSON text known now, cast to JSON: its numbers as written (docs/functions.md, JSON numbers)
        if ($call instanceof Call && $call->fn === Func::Cast && $call->option === SqlType::Json->value && $text !== null) {
            return $this->dialect->exactJson($this->ref($q, $first), $text);
        }

        // A column or value of JSON is read as JSON whatever it is kept as (json, text): an operation on it means JSON.
        $raw = array_map(
            fn (Expression $a): string => $a->sqlType() === SqlType::Json && !$a instanceof Call
                ? 'CAST(' . $this->ref($q, $a) . ' AS ' . $this->dialect->castType(SqlType::Json) . ')'
                : $this->ref($q, $a),
            $call->arguments->toArray(),
        );
        // numbers alone, no column to tell their type: 1 + 1, 9 < 10
        $numbers = [SqlType::Integer, SqlType::Numeric, SqlType::Float];
        $constant = static fn (Expression $a): bool => ($a instanceof Literal && $a->value !== null || $a instanceof Param) && in_array($a->sqlType(), $numbers, true);

        if (($call instanceof Operator || $call instanceof Call && in_array($call->fn, [Func::Greatest, Func::Least], true)) && $call->arguments->all($constant)) {
            $raw = array_map(fn (string $sql, Expression $a): string => $this->dialect->constant($sql, $a->sqlType(), self::valueOf($a)), $raw, $call->arguments->toArray());
        } elseif (
            // total > 5.5, total * 1.5: next to a whole number PostgreSQL would read the parameter as a whole one too
            ($call instanceof Operator || $call instanceof Coalesce || $call instanceof CaseWhen
                || $call instanceof Call && in_array($call->fn, [Func::Greatest, Func::Least, Func::Nullif, Func::Same], true))
            && ($this->dialect->fractionsAreText() || !$call->arguments->any(self::isFractionColumn(...)))
        ) {
            $raw = array_map(fn (string $sql, Expression $a): string => self::isFraction($a) ? $this->dialect->constant($sql, SqlType::Numeric, self::valueOf($a)) : $sql, $raw, $call->arguments->toArray());
        }

        // Operators nested in operators get parentheses; arguments of function-style calls need none.
        $args = array_map(
            static fn (Expression $a, string $sql): string => $a instanceof Operator ? '(' . $sql . ')' : $sql,
            $call->arguments->toArray(),
            $raw,
        );

        return match (true) {
            $call instanceof Equals => "$args[0] = $args[1]",
            $call instanceof NotEquals => "$args[0] <> $args[1]",
            $call instanceof Greater => "$args[0] > $args[1]",
            $call instanceof GreaterOrEquals => "$args[0] >= $args[1]",
            $call instanceof Less => "$args[0] < $args[1]",
            $call instanceof LessOrEquals => "$args[0] <= $args[1]",
            $call instanceof AllOf => implode(' AND ', $args),
            $call instanceof AnyOf => implode(' OR ', $args),
            $call instanceof Not => "NOT $args[0]",
            $call instanceof IsNull => "$args[0] IS NULL",
            $call instanceof Plus => "$args[0] + $args[1]",
            $call instanceof Minus => "$args[0] - $args[1]",
            $call instanceof Times => "$args[0] * $args[1]",
            $call instanceof Divide => $this->dialect->divide($args[0], $args[1]),
            $call instanceof In => $args[0] . ' IN (' . implode(', ', array_slice($raw, 1)) . ')',
            $call instanceof Like => "$args[0] LIKE $args[1]" . (isset($args[2]) ? " ESCAPE $args[2]" : ''),
            $call instanceof Between => "$args[0] BETWEEN $args[1] AND $args[2]",
            $call instanceof CaseWhen => $this->renderCase($raw),
            $call instanceof Coalesce => 'COALESCE(' . implode(', ', $raw) . ')',
            $call instanceof Lower => "LOWER($raw[0])",
            $call instanceof Upper => "UPPER($raw[0])",
            $call instanceof Length => $this->dialect->length($raw[0]),
            $call instanceof Concat => $this->dialect->concat($args),
            $call instanceof Now => 'NOW()',
            $call instanceof Random => $this->dialect->random(),
            $call instanceof \EugeneErg\Preparer\Expression\Function\ArrayValue => $this->dialect->arrayValue($raw, $call->of),
            $call instanceof \EugeneErg\Preparer\Expression\Function\RangeCall => $this->dialect->call(
                $call->fn,
                $call->option,
                array_map(
                    fn (string $sql, Expression $e): string => ($e instanceof Literal && !$e->moment) || $e instanceof Param ? $this->dialect->typedValue($sql, $e->sqlType()) : $sql,
                    $raw,
                    $call->arguments->toArray(),
                ),
                array_map(static fn (Expression $e): SqlType => $e->sqlType(), $call->arguments->toArray()),
            ),
            $call instanceof \EugeneErg\Preparer\Expression\Function\ArrayCall => $this->dialect->call(
                $call->fn,
                $call->option,
                $raw,
                array_map(static fn (Expression $e): SqlType => $e->sqlType(), $call->arguments->toArray()),
            ),
            $call instanceof Call => $this->dialect->call(
                $call->fn,
                $call->option,
                array_map(
                    fn (string $sql, Expression $e): string => ($e instanceof Literal && !$e->moment) || $e instanceof Param ? $this->dialect->typedValue($sql, $e->sqlType()) : $sql,
                    $args,
                    $call->arguments->toArray(),
                ),
                array_map(static fn (Expression $e): SqlType => $e->sqlType(), $call->arguments->toArray()),
            ),
            $call instanceof Extract => $this->dialect->extract($call->part, $raw[0]),
            default => throw new LogicException('No rendering for ' . $call::class),
        };
    }

    /** @param list<string> $args c1, v1, c2, v2, …, [else] */
    private function renderCase(array $args): string
    {
        $sql = 'CASE';

        for ($i = 0; $i + 1 < count($args); $i += 2) {
            $sql .= ' WHEN ' . $args[$i] . ' THEN ' . $args[$i + 1];
        }

        return $sql . (count($args) % 2 === 1 ? ' ELSE ' . $args[count($args) - 1] : '') . ' END';
    }

    private function column(Node $node, string $name): string
    {
        if ($this->bare) {
            return $this->dialect->quote($name);
        }

        return ($node->qualifier ?? $this->dialect->quote((string) $node->alias)) . '.' . $this->dialect->quote($name);
    }

    private function param(int|float|string|bool|null|Param $value, bool $secret = false): string
    {
        $root = $this->root ?? $this;

        if ($this->inline) {
            $text = $value instanceof Param
                ? throw new PlacementException(PlacementError::ParamInDdl, sprintf('Parameter :%s.', $value->name))
                : $this->dialect->literal($value);

            if ($secret) {
                $root->secretTexts[] = $text;
            }

            return $text;
        }

        $root->params[] = $value;

        if ($secret) {
            $root->secretParams[count($root->params) - 1] = true;
        }

        return self::PARAM . (count($root->params) - 1) . self::PARAM;
    }

    /** A secret written into the text: shown as '***' when the statement is printed. */
    public function secretText(string $text): string
    {
        $root = $this->root ?? $this;
        $root->secretTexts[] = $text;

        return $text;
    }

    /** Placeholders are numbered in text order, whatever order they were created in. */
    /** @return array<string, SqlType|\EugeneErg\Preparer\Expression\ArrayOf|\EugeneErg\Preparer\Expression\RangeOf|\EugeneErg\Preparer\Schema\ColumnType> the columns a statement returns: its select list or RETURNING */
    private static function resultColumns(Statement $statement): array
    {
        $values = match (true) {
            $statement instanceof SelectQuery => $statement->getSelect(),
            $statement instanceof InsertQuery, $statement instanceof ModifyingQuery => $statement->getReturning(),
            default => [],
        };

        return array_map(
            static fn ($v): SqlType|\EugeneErg\Preparer\Expression\ArrayOf|\EugeneErg\Preparer\Expression\RangeOf|ColumnType => \EugeneErg\Preparer\Expression\ArrayOf::of($v->expression)
                ?? \EugeneErg\Preparer\Expression\RangeOf::of($v->expression) ?? self::unscaled($v->expression)
                ?? (($set = \EugeneErg\Preparer\Expression\SetOf::of($v->expression)) !== null && $set->values !== [] && $v->expression->sqlType() === SqlType::Set ? ColumnType::set($set->values) : null)
                ?? $v->expression->sqlType(),
            $values,
        );
    }

    /**
     * An element of an array or an end of a range of numeric(), or what is counted from one (docs/ranges.md):
     * read without zeros after the point, as the whole array or range is — MySQL keeps one scale for a column of
     * every row.
     */
    private static function unscaled(Expression $value): ?ColumnType
    {
        // what is counted from one is of no set digits too: 1.5 * 2 is 3.0 in PostgreSQL, 3.000… in MySQL — 3 in both
        if ($value instanceof \EugeneErg\Preparer\Expression\Function\Arithmetic && $value->sqlType() === SqlType::Numeric) {
            foreach ($value->arguments as $argument) {
                if (self::unscaled($argument) !== null) {
                    return ColumnType::numeric();
                }
            }

            return null;
        }

        // UNNEST's value of an array of numeric()
        if ($value instanceof \EugeneErg\Preparer\Expression\Field && $value->source instanceof \EugeneErg\Preparer\Source\Unnest) {
            $of = $value->source->arrayOf($value->name);

            return $of !== null && !$of->nested() && $of->element->unscaled() ? $of->element : null;
        }

        // a number of JSON (->number(), ::numeric): of no set digits as well
        if ($value instanceof Call && $value->fn === Func::JsonNumber) {
            return ColumnType::numeric();
        }

        if (!$value instanceof Call || !in_array($value->fn, [Func::ArrayAt, Func::RangeLower, Func::RangeUpper], true) || $value->option === null) {
            return null;
        }

        $element = $value->fn === Func::ArrayAt
            ? \EugeneErg\Preparer\Expression\ArrayOf::parse($value->option)->element
            : \EugeneErg\Preparer\Expression\RangeOf::parse(explode('|', $value->option)[0])->element;

        return $element->unscaled() ? $element : null;
    }

    private function finish(string $sql): CompiledQuery
    {
        $params = [];
        $secret = [];
        $sql = (string) preg_replace_callback(
            '/\x00(\d+)\x00/',
            function (array $m) use (&$params, &$secret): string {
                if (isset($this->secretParams[(int) $m[1]])) {
                    $secret[] = count($params);
                }

                $params[] = $this->params[(int) $m[1]];

                return $this->dialect->placeholder(count($params));
            },
            $sql,
        );

        return new CompiledQuery(
            $sql,
            $params,
            $this->columns,
            [],
            $secret,
            array_values(array_unique($this->secretTexts)),
            $this->dialect->literal(...),
            $this->searches ? $this->dialect->searchSeesUncommitted() : null,
        );
    }
}
