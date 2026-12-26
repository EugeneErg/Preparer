<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Expression\ValueQuery;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Compiler\Placement\Repeat;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\JsonMembers;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Series;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\UnionPart;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Routine\Row;
use EugeneErg\Preparer\Schema\SessionVariable;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * A name: a column, a source, a property of it, a value taken from a subquery.
 *
 * @internal
 */
final class NameBuilder
{
    /** @var \WeakMap<Union, true> unions without lists: each column is taken when it is asked for */
    private \WeakMap $asked;

    /** @var \WeakMap<Rows, Scope> the names inside a query written in a string */
    private \WeakMap $inside;

    /** @var \WeakMap<Unnest, true> of described JSON, without names: its columns are the members, as those of a row are */
    private \WeakMap $spread;

    /** @var \WeakMap<Table, Table> a table where it stands in the string => the object put there */
    private \WeakMap $tables;

    /** @var array<string, Expression> the parameters and variables of a function by their names in lower case, 'o.total' of the row of a loop */
    public array $arguments = [];

    /** @var array<string, Row> NEW and OLD of a trigger, in lower case */
    public array $rows = [];

    /** @var array<string, Table> the rows of a statement, in its trigger */
    public array $changed = [];

    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
        $this->asked = new \WeakMap();
        $this->inside = new \WeakMap();
        $this->spread = new \WeakMap();
        $this->tables = new \WeakMap();
    }

    /** {$users} a JOIN {$users} b: each place is a table of its own, the first — the object itself. */
    public function occurrence(Table $table): Table
    {
        $here = isset($this->tables[$table]) ? $table->copy() : $table;
        $this->tables[$here] = $table;

        return $here;
    }

    /** {$users} TABLESAMPLE …: {$users}.id is of the sample. */
    public function sampled(Table $here, Table $sample): Table
    {
        $this->tables[$sample] = $this->tables[$here] ?? $here;

        return $sample;
    }

    /** What {$users} means in {$users}.id: the table where it stands, when it stands in one place that is seen from here. */
    public function meant(Node $node, object $object, Scope $scope): object
    {
        $found = [];

        for ($at = $scope; $at !== null; $at = $at->parent) {
            foreach ($at->sources as $source) {
                if ($source instanceof Table && ($this->tables[$source] ?? null) === $object) {
                    $name = $at->nameOf($source);
                    $found[$name === null || strcasecmp($name, $source->getName()) === 0 ? '' : $name][] = $source;
                }
            }
        }

        // the one without a name of its own is called so
        $of = $found[''] ?? array_merge([], ...array_values($found));
        unset($found['']);

        return count($of) < 2 ? $of[0] ?? $object : throw $this->tree->error($node, $found === []
            ? 'This table stands here twice: name each, {$users} a JOIN {$users} b ON a.id = b.id.'
            : sprintf('This table stands here as %s: write which one.', implode(' and ', array_map(static fn (int|string $n): string => '"' . $n . '"', array_keys($found)))));
    }

    public function spread(Node $node, Unnest $source): void
    {
        if (count($source->names) !== 2) {
            return; // of several arrays
        }

        $members = JsonMembers::of($source->value()->expression);

        if (isset($members['ordinality'])) {
            throw $this->tree->error($node, 'The items have a member "ordinality", as the number of an item is named: name the item, AS u (item), and write item.ordinality.');
        }

        if ($members !== []) {
            $this->spread[$source] = true;
        }
    }

    /** x.name of JSON described with Column::json([…]) */
    public function memberOf(Node|Token $node, Expression $value, string $name): Expression
    {
        if ($value->sqlType() !== SqlType::Json) {
            throw $this->tree->error($node, sprintf('".%s" is of JSON described with its members, Column::json([…]); this is not JSON.', $name));
        }

        $members = JsonMembers::of($value);

        return match (true) {
            isset($members[$name]) => JsonMembers::read($value, $name, $members[$name])->expression,
            $members === [] => throw $this->tree->error($node, sprintf('What this JSON holds is not described: Column::json([\'%1$s\' => …]) in the table, or JSON_VALUE(json, \'$.%1$s\' RETURNING … ERROR ON ERROR).', $name)),
            default => throw $this->tree->error($node, sprintf('This JSON has no member "%s" described, only %s.', $name, implode(', ', array_keys($members)))),
        };
    }

    /** @param list<string> $path whether these members are described, one inside another */
    private function holds(Expression $value, array $path): bool
    {
        foreach ($path as $name) {
            $members = $value->sqlType() === SqlType::Json ? JsonMembers::of($value) : [];

            if (!isset($members[$name])) {
                return false;
            }

            $value = JsonMembers::read($value, $name, $members[$name])->expression;
        }

        return true;
    }

    /**
     * What a name with dots may be: a column of a source inside a query (x.o.id), of a source (o.id), or a column alone
     * (data) — and after it members of described JSON. Each reading that is possible here, as text.
     *
     * @param non-empty-list<string> $names
     * @return array<string, array{Expression, list<string>}>
     */
    private function readings(Node $node, array $names, Scope $scope): array
    {
        $found = [];
        $sources = $scope->find($names[0]);
        $source = count($sources) === 1 ? $sources[0] : null;

        if ($source instanceof Rows && isset($names[2]) && ($inner = $this->namesOf($source)?->own($names[1])) !== null && $this->has($inner, $names[2]) !== false) {
            $value = $this->property($source->of($inner), $names[2], $node);
            $rest = array_slice($names, 3);
            $found += $this->holds($value, $rest) ? [sprintf('the column "%s" of "%s" inside "%s"', $names[2], $names[1], $names[0]) => [$value, $rest]] : [];
        }

        if ($source !== null && $this->has($source, $names[1]) === true) {
            $value = $this->property($source, $names[1], $node);
            $rest = array_slice($names, 2);
            $found += $this->holds($value, $rest) ? [sprintf('the column "%s" of "%s"', $names[1], $names[0]) => [$value, $rest]] : [];
        }

        for ($at = $scope; $at !== null; $at = $at->parent) {
            if (array_filter($at->sources, fn (Source $s): bool => $this->has($s, $names[0]) === true) === []) {
                continue;
            }

            // only one described so: whether others have such a column matters when nothing else it may be
            $has = array_values(array_filter($at->sources, fn (Source $s): bool => $this->has($s, $names[0]) === true));
            $value = $source !== null && $found !== [] || count($has) === 1 ? $this->property($has[0], $names[0], $node) : $this->among($node, $names[0], $at->sources, $at->common);
            $rest = array_slice($names, 1);
            $found += $value !== null && $this->holds($value, $rest) ? [sprintf('the member "%s" of the column "%s"', $names[1], $names[0]) => [$value, $rest]] : [];

            break;
        }

        return $found;
    }

    public function written(Rows $query, Scope $scope): void
    {
        $this->inside[$query] = $scope;
    }

    private function namesOf(Rows $query): ?Scope
    {
        return $this->inside[$query] ?? $this->inside[$query->rows()] ?? null;
    }

    /**
     * o of x.o.id: a source inside the query x, as this reading of it has it, and the rows o.count() is of there.
     *
     * @return array{Source, ?Rows}
     */
    public function sourceInside(Node $node, string $name, string $inner, Scope $scope): array
    {
        $query = $this->sourceNamed($node, $name, $scope);
        $names = $query instanceof Rows ? $this->namesOf($query) : null;
        $source = $names?->own($inner);

        if (!$query instanceof Rows || $names === null || $source === null) {
            throw $this->tree->error($node, sprintf('"%s" has no source "%s" inside: x.o.id is of (FROM orders o …) x.', $name, $inner));
        }

        $rows = $names->rowsOf($source);

        return [$query->of($source), $rows === null ? null : $query->of($rows)];
    }

    public function sourceNamed(Node $node, string $name, Scope $scope): Source
    {
        $sources = $scope->find($name);

        return count($sources) === 1 ? $sources[0] : throw $this->tree->error($node, $sources === []
            ? sprintf('No source named "%s".', $name)
            : sprintf('"%s" names a source in several subqueries: write x.%1$s.column of the subquery x, or give them other names.', $name));
    }

    /** NEW.total */
    /**
     * Rows read by these names while $read does its work, beside those named already.
     *
     * @template T
     * @param array<string, Row> $rows
     * @param \Closure(): T $read
     * @return T
     */
    public function withRows(array $rows, \Closure $read): mixed
    {
        $before = $this->rows;
        $this->rows = [...$before, ...$rows];

        try {
            return $read();
        } finally {
            $this->rows = $before;
        }
    }

    public function ofRow(Node $node, string $row, string $column): Expression
    {
        try {
            return ($this->rows[strtolower($row)] ?? throw $this->tree->error($node, sprintf('There is no row "%s" here.', $row)))->__get($column)->expression;
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** {$object} followed by .column or .method(…) */
    public function reference(Node $node, Scope $scope): Expression
    {
        $object = $this->meant($node, $this->tree->object($this->tree->token($node, 'object')), $scope);
        $members = $this->tree->nodes($node);

        if ($object instanceof SessionVariable) {
            $object = $object();
        }

        if ($object instanceof AbstractType) {
            $value = $object->expression;

            foreach ($members as $m) {
                $value = $m->name === 'property'
                    ? $this->memberOf($node, $value, $this->tree->unquote($this->tree->token($m, 'name')->value))
                    : throw $this->tree->error($node, 'A value has no methods here.');
            }

            return $value;
        }

        $member = $members[0] ?? throw $this->tree->error($node, 'Write which column: {$table}.name, or a method: {$query}.count().');

        $name = $this->tree->unquote($this->tree->token($member, 'name')->value);

        if (count($members) > 1) {
            if (array_filter($members, static fn (Node $m): bool => $m->name !== 'property') !== []) {
                throw $this->tree->error($node, 'One member after an object: {$table}.name or {$query}.count().');
            }

            $value = $this->property($object, $name, $node);

            foreach (array_slice($members, 1) as $m) {
                $value = $this->memberOf($node, $value, $this->tree->unquote($this->tree->token($m, 'name')->value));
            }

            return $value;
        }

        $name = $this->tree->unquote($this->tree->token($member, 'name')->value);

        if ($member->name === 'property') {
            return $this->property($object, $name, $node);
        }

        $object = $object instanceof Source ? $scope->rowsOf($object) : null;

        if ($object === null) {
            throw $this->tree->error($node, 'Methods are called on queries and on sources attached by CORRELATE: {$query}.count().');
        }

        return $this->builder->calls->method($object, $name, $member, $scope);
    }

    /** (SELECT …) as a value, of a view read back: the query is built in this scope, so the condition sees its names. */
    public function subqueryValue(Node $node, Scope $scope): Expression
    {
        $written = $this->tree->nodes($node)[0];
        $this->tree->onlyInFrom($node, 'CORRELATE orders o ON …, then its value: o.total, o.max(o.total), o.count().');
        $this->builder->queries->namelessSelect = $this->tree->nodes($written)[0];
        $query = $this->builder->queries->asQuery($this->builder->queries->query($written, $scope));

        try {
            return new ValueQuery($query);
        } catch (\LogicException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    public function subqueryCall(Node $node, Scope $scope): Expression
    {
        $parts = $this->tree->nodes($node);
        $this->tree->withoutList($parts[0]);
        $query = $this->builder->queries->query($parts[0], $scope);

        if (!$query instanceof Rows || count($parts) !== 2 || $parts[1]->name !== 'method') {
            throw $this->tree->error($node, 'Write one method of a query: (FROM …).every(condition).');
        }

        return $this->builder->calls->method($query, $this->tree->unquote($this->tree->token($parts[1], 'name')->value), $parts[1], $scope);
    }

    public function property(object $object, string $name, Node|Token $node): Expression
    {
        return match (true) {
            $object instanceof Table, $object instanceof View, $object instanceof Recursive => $this->columnOf($object, $name, $node),
            $object instanceof Changed => (isset($object->{$name}) ? $object->__get($name) : throw $this->tree->error($node, sprintf('The change returns no "%s": add it to RETURNING.', $name)))->expression,
            $object instanceof Unnest && isset($this->spread[$object]) && strcasecmp($name, 'ordinality') !== 0 => $this->memberOf($node, $object->value()->expression, $name),
            $object instanceof Unnest => ($object->column($name) ?? throw $this->tree->error($node, sprintf('UNNEST has no column "%s".', $name)))->expression,
            $object instanceof Series => (strcasecmp($name, $object->name) === 0 ? $object->value() : throw $this->tree->error($node, sprintf('The series has one column, "%s".', $object->name)))->expression,
            $object instanceof Union && !isset($object->all()[$name]) && ($object->all() === [] || isset($this->asked[$object])) => $this->ofEach($object, $name, $node),
            $object instanceof Union => ($object->all()[$name] ?? throw $this->tree->error($node, sprintf('The union selects no "%s".', $name)))->expression,
            $object instanceof Values => in_array($name, $object->columns, true)
                ? new Field($object, $name, $object->typical($name)?->sqlType() ?? SqlType::Unknown)
                : throw $this->tree->error($node, sprintf('The rows have no column "%s".', $name)),
            $object instanceof UnionPart => new Field($object->union, $name, SqlType::Unknown, $object->number),
            // (FROM orders o …) x read twice: the column of its source, as this reading has it
            $object instanceof Rows && $object->getOrigin() !== null && !$object->isHandle() && $object->getSelect() === [] && count($object->getJoins()) === 1
                => $this->property($object->of($object->getJoins()[0]->source), $name, $node),
            $object instanceof Rows && !$object->isHandle() && $object->getSelect() === [] && count($object->getJoins()) > 1 => $this->ofSeveral($object, $name, $node),
            // A second reading of a query (WITH read twice): its own column, not the first reading's sources.
            $object instanceof Rows && $object->getOrigin() !== null && !$object->isHandle() => new Field(
                $object,
                $name,
                ($object->getSelect()[$name] ?? throw $this->tree->error($node, sprintf('The query selects no "%s".', $name)))->expression->sqlType(),
            ),
            // (FROM orders o …) x: without a list x.total is o.total
            $object instanceof Rows && $object->getSelect() === [] && count($object->getJoins()) === 1 => $this->property($object->getJoins()[0]->source, $name, $node),
            $object instanceof Rows => isset($object->getSelect()[$name]) ? $object->column($name)->expression : throw $this->tree->error($node, sprintf('The query selects no "%s".', $name)),
            default => throw $this->tree->error($node, 'This object has no columns.'),
        };
    }

    private function columnOf(Table|View|Recursive $source, string $name, Node|Token $node): Expression
    {
        try {
            return ($source instanceof Recursive ? $source->named($name) : $source->__get($name))->expression;
        } catch (\LogicException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** (FROM orders o JOIN users u ON …) x: x.total of the one that has it, as total alone would be inside. */
    private function ofSeveral(Rows $query, string $name, Node|Token $node): Expression
    {
        $names = $this->namesOf($query);
        $found = $names === null ? null : $this->among($node, $name, $names->sources, $names->common, 'x.o');

        if ($found instanceof Field && $query->getOrigin() !== null) {
            return $this->property($query->of($found->source), $found->name, $node);
        }

        return $found !== null && $query->getOrigin() === null
            ? $found
            : throw $this->tree->error($node, sprintf('The query has no list and no column "%s" for sure: write x.o.%1$s, o being its source inside.', $name));
    }

    /** (FROM users UNION ALL FROM archive) x: without lists x.id is the id of each part. */
    private function ofEach(Union $union, string $name, Node|Token $node): Expression
    {
        // of UNION and the others the columns say which rows are equal: not those that happen to be read
        if ($union->distinct || $union->getOperator() !== SetOperator::Union) {
            throw $this->tree->error($node, 'Which columns the parts have is not known, and rows are equal by all of them: name them, SELECT a, b FROM …, or describe the tables.');
        }

        foreach ($union->parts as $part) {
            $source = $part->getJoins()[0]->source ?? null;

            if ($source === null || count($part->getJoins()) !== 1) {
                throw $this->tree->error($node, 'The parts of the union have no list of columns, and one is of several tables: name them, SELECT a, b FROM ….');
            }

            $part->list($name, AbstractType::of($this->property($source, $name, $node)));
        }

        $this->asked[$union] = true;

        return $union->all()[$name]->expression;
    }

    /** alias.column, or column alone when the query has one table */
    public function column(Node $node, Scope $scope): Expression
    {
        $names = array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($node, 'name'));

        if (count($names) > 1) {
            $readings = $this->readings($node, $names, $scope);

            if (count($readings) > 1) {
                throw $this->tree->error($node, sprintf('"%s" may be %s: name the source otherwise.', implode('.', $names), implode(' and ', array_keys($readings))));
            }

            foreach ($readings as [$value, $rest]) {
                foreach ($rest as $member) {
                    $value = $this->memberOf($node, $value, $member);
                }

                return $value;
            }
        }

        if (count($names) > 1 && isset($this->rows[strtolower($names[0])]) && $scope->find($names[0]) === []) {
            $value = $this->ofRow($node, $names[0], $names[1]);

            foreach (array_slice($names, 2) as $member) {
                $value = $this->memberOf($node, $value, $member);
            }

            return $value;
        }

        if (count($names) > 2 && count($sources = $scope->find($names[0])) === 1 && !($sources[0] instanceof Rows && $this->namesOf($sources[0])?->own($names[1]) !== null)) {
            // says what is wrong with it
            $value = $this->property($sources[0], $names[1], $node);

            if ($sources[0] instanceof Rows && count($names) === 3 && $value->sqlType() !== SqlType::Json) {
                $this->sourceInside($node, $names[0], $names[1], $scope); // no such source inside
            }

            foreach (array_slice($names, 2) as $member) {
                $value = $this->memberOf($node, $value, $member);
            }

            return $value;
        }

        if (count($names) > 3) {
            throw $this->tree->error($node, sprintf('"%s" is nothing here: members are of a column of described JSON, o.data.client.', implode('.', $names)));
        }

        if (count($names) === 3) {
            return $this->property($this->sourceInside($node, $names[0], $names[1], $scope)[0], $names[2], $node);
        }

        // a column of the row of a loop: o.total of FOR o AS …
        if (count($names) === 2 && isset($this->arguments[strtolower($names[0] . '.' . $names[1])]) && $scope->find($names[0]) === []) {
            return $this->arguments[strtolower($names[0] . '.' . $names[1])];
        }

        if (count($names) === 2) {
            return $this->property($this->sourceNamed($node, $names[0], $scope), $names[1], $node);
        }

        // a parameter of the function whose body this is
        if (($argument = $this->arguments[strtolower($names[0])] ?? null) !== null) {
            for ($at = $scope; $at !== null; $at = $at->parent) {
                if (array_filter($at->sources, fn (Source $s): bool => $this->has($s, $names[0]) === true) !== []) {
                    throw $this->tree->error($node, sprintf('"%s" is a parameter and a column: write source.%1$s for the column, or name the parameter otherwise.', $names[0]));
                }
            }

            return $argument;
        }

        $selected = $scope->reading ? $scope->selected[strtolower($names[0])] ?? null : null;

        if ($scope->columnsFirst && (isset($scope->common[strtolower($names[0])]) || array_filter($scope->sources, fn (Source $s): bool => $this->has($s, $names[0]) !== false) !== [])) {
            $selected = null;
        }

        if ($selected !== null) {
            $own = $selected instanceof Field && strtolower($selected->name) === strtolower($names[0])
                || $selected === ($scope->common[strtolower($names[0])] ?? null)?->value;

            foreach ($own ? [] : $scope->sources as $source) {
                if (($source instanceof Table && $source->getColumns() !== [] || $source instanceof View) && isset($source->{$names[0]})
                    || array_filter($scope->selected, static fn (Expression $e): bool => in_array($names[0], Walk::columnsOf($e, $source), true)) !== []) {
                    throw $this->tree->error($node, sprintf('"%s" is a column and a name of the select list: write source.%1$s, or name the list\'s otherwise.', $names[0]));
                }
            }

            if ($scope->again && Repeat::random($selected)) {
                throw $this->tree->error($node, sprintf('"%s" is random: read once more it would be another number.', $names[0]));
            }

            return $selected;
        }

        // the nearest query that has it, as in SQL; the names of a query around are read from inside
        for ($at = $scope; $at !== null; $at = $at->parent) {
            $found = $this->among($node, $names[0], $at->sources, $at->common);

            if ($found !== null) {
                return $found;
            }
        }

        return count($scope->sources) === 1
            ? $this->property($scope->sources[0], $names[0], $node) // says what it has not
            : throw $this->tree->error($node, sprintf('No source here has a column "%s".', $names[0]));
    }

    /**
     * The column that a name alone means among these sources: null when none has it, an error when it may be of two.
     *
     * @param list<Source> $sources
     * @param array<string, CommonColumn> $common
     */
    public function among(Node|Token $at, string $name, array $sources, array $common, string $source = 'source'): ?Expression
    {
        $one = $common[strtolower($name)] ?? null;
        $rest = $one === null ? $sources : array_values(array_filter($sources, static fn (Source $s): bool => !in_array($s, $one->of, true)));
        $has = array_values(array_filter($rest, fn (Source $s): bool => $this->has($s, $name) === true));
        $may = array_values(array_filter($rest, fn (Source $s): bool => $this->has($s, $name) === null));

        return match (true) {
            count($has) + count($may) + ($one === null ? 0 : 1) > 1 => throw $this->tree->error($at, sprintf(
                $may === [] ? 'Column "%s" is ambiguous here: write %2$s.%1$s.' : 'Column "%s" is ambiguous here, not every table is described: write %2$s.%1$s.',
                $name,
                $source,
            )),
            $one !== null => $one->value,
            $has !== [], $may !== [] => $this->property($has[0] ?? $may[0], $name, $at),
            default => null,
        };
    }

    /** Whether the source has the column; null — a table that is not described may have any. */
    public function has(Source $source, string $name): ?bool
    {
        $names = $this->known($source);

        return $names === null ? null : in_array($name, $names, true);
    }

    /** @return list<string>|null the columns of the source, null when they are not known */
    public function known(Source $source): ?array
    {
        $names = match (true) {
            $source instanceof Table => array_keys($source->getColumns()),
            $source instanceof View => array_keys($source->all()),
            // (FROM orders o …) x: without a list its columns are those of its source
            $source instanceof Rows && $source->getSelect() === [] && count($source->getJoins()) === 1 => $this->known($source->getJoins()[0]->source) ?? [],
            $source instanceof Rows => array_keys($source->getSelect()),
            $source instanceof Changed => array_keys($source->change->getReturning()),
            $source instanceof Recursive => $source->names(),
            $source instanceof Values => $source->columns,
            $source instanceof Union => array_keys($source->all()),
            $source instanceof Unnest && isset($this->spread[$source]) => [...array_keys(JsonMembers::of($source->value()->expression)), 'ordinality'],
            $source instanceof Unnest => $source->names,
            $source instanceof Series => [$source->name],
            default => [],
        };

        return $names === [] ? null : array_map(static fn (int|string $n): string => (string) $n, $names);
    }
}
