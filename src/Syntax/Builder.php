<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Type\StringType;
use EugeneErg\Preparer\Query\Notify;
use EugeneErg\Preparer\Query\Unlisten;
use EugeneErg\Preparer\Query\Listen;
use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Enum\TableLock;
use EugeneErg\Preparer\Query\Explain;
use EugeneErg\Preparer\Query\LockTable;
use EugeneErg\Preparer\Query\CallProcedure;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\SetVariable;
use EugeneErg\Preparer\Schema\SessionVariable;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * Turns the parse tree of SqlGrammar into the same objects the API builds by hand. Nothing is compiled here: the result
 * goes to the usual compilers. Each part of the syntax is read by a builder of its own; here they find one another.
 *
 * @internal
 */
final class Builder
{
    public readonly Tree $tree;

    public readonly QueryBuilder $queries;

    public readonly WithBuilder $with;

    public readonly ChangeBuilder $changes;

    public readonly SourceBuilder $sources;

    public readonly ExpressionBuilder $expressions;

    public readonly ComparisonBuilder $comparisons;

    public readonly NameBuilder $names;

    public readonly FunctionBuilder $functions;

    public readonly CallBuilder $calls;

    public readonly CastBuilder $casts;

    public readonly JsonBuilder $json;

    public readonly JsonTableBuilder $jsonTables;

    public readonly ArrayBuilder $arrays;

    public readonly BitsBuilder $bits;

    public readonly IntervalBuilder $intervals;

    /**
     * @param array<string, int|float|string|bool|\DateTimeInterface|\BackedEnum|null|\EugeneErg\Preparer\Secret|array<mixed>> $bindings
     * @param bool $native the text a database wrote (a view, a default): its own spellings are read too;
     *     a program's string has one spelling per operation (docs/syntax.md, C5)
     */
    public function __construct(string $subject, array $bindings, bool $native = false)
    {
        $this->tree = new Tree($subject, $bindings, $native);
        $this->queries = new QueryBuilder($this, $this->tree);
        $this->with = new WithBuilder($this, $this->tree);
        $this->changes = new ChangeBuilder($this, $this->tree);
        $this->sources = new SourceBuilder($this, $this->tree);
        $this->expressions = new ExpressionBuilder($this, $this->tree);
        $this->comparisons = new ComparisonBuilder($this, $this->tree);
        $this->names = new NameBuilder($this, $this->tree);
        $this->functions = new FunctionBuilder($this, $this->tree);
        $this->calls = new CallBuilder($this, $this->tree);
        $this->casts = new CastBuilder($this, $this->tree);
        $this->json = new JsonBuilder($this, $this->tree);
        $this->jsonTables = new JsonTableBuilder($this, $this->tree);
        $this->arrays = new ArrayBuilder($this, $this->tree);
        $this->bits = new BitsBuilder($this, $this->tree);
        $this->intervals = new IntervalBuilder($this, $this->tree);
    }

    public function statement(Node $root): Statement
    {
        $nodes = $this->tree->nodes($root);
        $explain = ($nodes[0] ?? null)?->name === 'explain' ? array_shift($nodes) : null;
        $with = ($nodes[0] ?? null)?->name === 'with' ? array_shift($nodes) : null;
        $node = $nodes[0] ?? throw $this->tree->error($root, 'Empty statement.');
        $pushed = $this->with->pushWith($with);
        $result = match ($node->name) {
            'query' => $this->queries->topQuery($node),
            'insert' => $this->changes->insert($node),
            'merge' => $this->changes->merge($node),
            'update', 'delete' => $this->changes->changing($node),
            'createTable', 'alterTable', 'commentOn', 'setConstraints', 'createSequence', 'restartSequence', 'dropSequence', 'dropTable', 'truncate', 'analyzeTable', 'createIndex', 'dropIndex',
            'createView', 'dropView', 'refresh', 'createSchema', 'dropSchema', 'createCollation', 'dropCollation', 'createDatabase', 'dropDatabase', 'createFunction', 'dropFunction', 'createProcedure', 'dropProcedure', 'createTrigger', 'dropTrigger', 'createPolicy', 'dropPolicy' => (new DdlBuilder($this, $this->tree))->statement($node),
            'setVariable' => $this->setVariable($node),
            'lockTable' => $this->lockTable($node),
            'notify' => new Notify(
                $this->tree->unquote($this->tree->token($node, 'name')->value),
                ($message = $this->tree->nodes($node)[0] ?? null) === null ? '' : new StringType($this->expressions->expr($message, new Scope())),
            ),
            'listen' => $this->listen($node),
            'call' => $this->call($node),
            'createUser', 'alterUser', 'dropUser', 'renameUser', 'grant', 'revoke', 'changeOwner' => (new AccessBuilder($this->tree))->statement($node),
            default => throw $this->tree->error($node, 'Unexpected ' . $node->name . '.'),
        };
        $this->queries->checkShaped($node);
        $this->with->checkRead($pushed);
        $this->with->popWith($pushed);
        $this->tree->checkBindings($root);

        try {
            return $explain === null ? $result : new Explain($result, $explain->get('analyze') !== null);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($root, $e->getMessage());
        }
    }

    /** FROM … WHERE …: rows, a source */
    public function source(Node $root): Rows
    {
        $node = $this->tree->first($root, 'query', false) ?? throw $this->tree->error($root, 'A source is written FROM orders o WHERE ….');
        $this->tree->withoutList($node);
        $query = $this->queries->asQuery($this->queries->query($node, null));
        $this->tree->checkBindings($root);

        return $query;
    }

    /** INSERT, UPDATE or DELETE inside a function */
    public function change(Node $node): InsertQuery|ModifyingQuery
    {
        $nodes = $this->tree->nodes($node);
        $pushed = $this->with->pushWith($nodes[0]->name === 'with' ? array_shift($nodes) : null);
        $change = $nodes[0]->name === 'insert' ? $this->changes->insert($nodes[0]) : $this->changes->modifying($nodes[0]);
        $this->with->checkRead($pushed);
        $this->with->popWith($pushed);

        return $change;
    }

    private function call(Node $node): CallProcedure
    {
        $procedure = $this->tree->object($this->tree->token($node, 'object'));

        if (!$procedure instanceof DbProcedure) {
            throw $this->tree->error($node, 'CALL is of a procedure: new DbProcedure(\'pay\', …) (docs/routines.md).');
        }

        try {
            return $procedure(...array_map(fn (Node $a): AbstractType => AbstractType::of($this->expressions->expr($a, new Scope())), $this->tree->nodes($node)));
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    private function listen(Node $node): Listen|Unlisten
    {
        $channel = $node->get('all') === null ? $this->tree->unquote($this->tree->token($node, 'name')->value) : null;

        return $node->get('no') !== null
            ? new Unlisten($channel)
            : new Listen($channel ?? throw $this->tree->error($node, 'LISTEN is of one channel: * is of UNLISTEN.'));
    }

    private function lockTable(Node $node): LockTable
    {
        if ($node->get('mode') === null) {
            throw $this->tree->error($node, 'Say what is left to others: LOCK TABLE orders IN EXCLUSIVE MODE — to read, IN ACCESS EXCLUSIVE MODE — nothing (docs/locks.md).');
        }

        return new LockTable(
            array_map((new DdlBuilder($this, $this->tree))->table(...), $this->tree->all($node, 'ddlTarget')),
            TableLock::from(strtoupper((string) preg_replace('/\s+/', ' ', trim($this->tree->token($node, 'mode')->value)))),
            $node->get('noWait') !== null,
        );
    }

    private function setVariable(Node $node): SetVariable
    {
        $variable = $this->tree->object($this->tree->token($node, 'object'));

        if (!$variable instanceof SessionVariable) {
            throw $this->tree->error($node, 'SET is of a variable of the connection: new SessionVariable(\'app.user_id\', …) (docs/routines.md).');
        }

        try {
            return $variable->set(AbstractType::of($this->expressions->expr($this->tree->nodes($node)[0], new Scope())));
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** An expression alone; with $table, bare names are its columns (a CHECK or DEFAULT read from the database). */
    public function fragment(Node $root, ?Table $table = null): AbstractType
    {
        $node = $this->tree->nodes($root)[0] ?? throw $this->tree->error($root, 'Empty expression.');
        $scope = new Scope($table === null ? null : new Rows());

        if ($table !== null) {
            $scope->add($table, $table->getName());
        }

        $result = AbstractType::of($this->expressions->expr($node, $scope));
        $this->tree->checkBindings($root);

        return $result;
    }
}
