<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Schema\Sequence;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\TimeUnit;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Source\Table;

/**
 * The parse tree read: its nodes and words, the values bound to :names, errors that say where.
 *
 * @internal
 */
final class Tree
{
    /** @var array<string, true> */
    private array $usedBindings = [];

    /**
     * @param array<string, int|float|string|bool|\DateTimeInterface|\BackedEnum|null|\EugeneErg\Preparer\Secret|array<mixed>> $bindings
     * @param bool $native the text a database wrote (a view, a default): its own spellings are read too;
     *     a program's string has one spelling per operation (docs/syntax.md, C5)
     */
    public function __construct(
        private readonly string $subject,
        private readonly array $bindings,
        public readonly bool $native = false,
    ) {
    }

    /**
     * One spelling per operation (C5): the standard's, else PostgreSQL's, else ours. Another one — a database's
     * own or a synonym — is refused with the one to write, unless the text is a database's (a view read back).
     */
    public function canonical(Node|Token|null $at, string $write): void
    {
        if (!$this->native) {
            throw $this->error($at, 'Write ' . $write . ' (one spelling per operation: docs/syntax.md, C5).');
        }
    }

    /**
     * A query in the place of a value, or in EXISTS with a list: queries stand in FROM and JOIN only, and
     * SELECT is of the whole (docs/syntax.md, §3). What a database wrote is read as it is.
     */
    public function onlyInFrom(Node $at, string $write): void
    {
        if (!$this->native) {
            throw $this->error($at, 'A query stands in FROM and JOIN only. Write ' . $write);
        }
    }

    /** A query of FROM, JOIN, WITH: its list only where columns are put side by side — the parts of a set operation. */
    public function withoutList(Node $query): void
    {
        if ($this->native || ($select = $this->alone($query)) === null || $select->get('selectWord') === null) {
            return;
        }

        throw $this->error($select, 'A query inside another needs no SELECT: ' . match (true) {
            $select->get('distinctOn') !== null => 'number its rows outside, FROM (FROM orders o) x WHERE x.row_number() OVER (PARTITION BY x.user_id ORDER BY x.id) = 1.',
            $select->get('distinct') !== null => 'its different values are (FROM orders o GROUP BY o.user_id) x, then x.user_id.',
            $this->first($select, 'source', false) === null => 'a row of values is (VALUES (1, 2)) x (a, b).',
            default => 'write (FROM orders o WHERE …) x, and what is taken of it outside: x.total, x.total * 2, x.count().',
        });
    }

    /** The one SELECT or FROM a query is, in whatever brackets; null for a set operation. */
    private function alone(Node $query): ?Node
    {
        if ($this->all($query, 'union') !== []) {
            return null;
        }

        foreach ($this->nodes($query) as $part) {
            if ($part->name === 'select') {
                return $part;
            }

            if ($part->name === 'part') {
                return $this->alone($this->first($part, 'query'));
            }
        }

        return null;
    }

    /** 'i' ignores case, 'c' (or nothing) does not — the same in both databases. */
    public function caseFlag(Node $node, ?Expression $flags): string
    {
        if ($flags === null) {
            return 'c';
        }

        return $flags instanceof Literal && in_array($flags->value, ['i', 'c'], true)
            ? $flags->value
            : throw $this->error($node, "The flags of a regular expression are 'i' (ignore case) or 'c'.");
    }

    public function unit(Node $node, Expression $text): TimeUnit
    {
        $unit = $text instanceof Literal && is_string($text->value) ? TimeUnit::tryFrom(strtolower($text->value)) : null;

        return $unit ?? throw $this->error($node, "The unit is written as text: 'second', 'minute', 'hour', 'day', 'week', 'month', 'quarter' or 'year'.");
    }

    /** ONLY orders of PostgreSQL: a table without its partitions, or without those that inherit it. */
    public function notOnly(Node $node): void
    {
        if (($only = $node->get('only')) instanceof Token) {
            throw $this->error($only, 'ONLY is not read: a table is always with its partitions. A table of that name is written in quotes, "only".');
        }
    }

    /** The node itself under wrappers that add nothing to it: a term of a sum or product, a unary without minus and without ::type, [i], -> or COLLATE after it. */
    public function unwrap(Node $node): Node
    {
        while (in_array($node->name, ['or', 'and', 'not', 'compare', 'bits', 'sum', 'product', 'unary', 'paren'], true)
            && count($this->nodes($node)) === 1 && $node->get('minus') === null && $node->get('negate') === null && $node->get('op') === null
            && $node->get('isNull') === null && $node->get('isJson') === null && $node->get('truth') === null) {
            $node = $this->nodes($node)[0];
        }

        return $node;
    }

    /** A :name given in the bindings, for AccessBuilder (passwords); marks it used. */
    public function binding(string $name): mixed
    {
        if (!array_key_exists($name, $this->bindings)) {
            return null;
        }

        $this->usedBindings[$name] = true;

        return $this->bindings[$name];
    }

    /**
     * The list given for the parameter this is, IN (:ids).
     *
     * @return list<mixed>|null
     */
    public function listGiven(Node $node): ?array
    {
        $param = $this->unwrap($node);
        $param = $param->name === 'primary' && count($this->nodes($param)) === 1 ? $this->nodes($param)[0] : $param;
        $list = $param->name === 'param' ? $this->binding($this->token($param, 'param')->groups['name'] ?? '') : null;

        return is_array($list) ? array_values($list) : null;
    }

    public function param(Node $node): Expression
    {
        $name = $this->token($node, 'param')->groups['name'] ?? '';

        if (array_key_exists($name, $this->bindings)) {
            $this->usedBindings[$name] = true;

            if (is_array($this->bindings[$name])) {
                throw $this->error($node, sprintf('A list is given for :%s, and a parameter is one value. A list is for IN (:%1$s).', $name));
            }

            return new Literal($this->bindings[$name]);
        }

        return new Param($name);
    }

    /** The number of LIMIT and OFFSET: 5, :n, {$n}. */
    public function rowCount(Token $token): int|Param
    {
        if (ctype_digit($token->value)) {
            return (int) $token->value;
        }

        try {
            if ($token->value[0] !== ':') {
                $object = $this->object($token);

                return Param::count($object instanceof AbstractType ? $object : throw new \InvalidArgumentException('A number of rows is a value: Sql::param(\'n\').'));
            }

            $name = substr($token->value, 1);

            if (!array_key_exists($name, $this->bindings)) {
                return new Param($name, SqlType::Integer);
            }

            $this->usedBindings[$name] = true;
            $value = $this->bindings[$name];

            return Param::count(is_int($value) || is_string($value) && ctype_digit($value) ? (int) $value : -1);
        } catch (\InvalidArgumentException $e) {
            throw $this->error($token, $e->getMessage());
        }
    }

    public function object(Token $token): object
    {
        if (preg_match('/' . Registry::pattern() . '/u', $token->value, $m) !== 1) {
            throw $this->error($token, 'Not an object token.');
        }

        return Registry::object((int) $m[1]);
    }

    /** @return list<Node> */
    public function nodes(Node $node): array
    {
        return array_values(array_filter($node->children, static fn ($c): bool => $c instanceof Node));
    }

    /** @return list<Token> */
    public function tokens(Node $node, string $name): array
    {
        return array_values(array_filter($node->children, static fn ($c): bool => $c instanceof Token && $c->name === $name));
    }

    public function token(Node $node, string $name): Token
    {
        return $this->tokens($node, $name)[0] ?? throw $this->error($node, 'Expected ' . $name . '.');
    }

    /** @return ($required is true ? Node : Node|null) */
    public function first(?Node $node, string $name, bool $required = true): ?Node
    {
        foreach ($node === null ? [] : $node->children as $child) {
            if ($child instanceof Node && $child->name === $name) {
                return $child;
            }
        }

        if ($required) {
            throw $this->error($node, 'Expected ' . $name . '.');
        }

        return null;
    }

    /** @return list<Node> */
    public function all(?Node $node, string $name): array
    {
        return $node === null ? [] : array_values(array_filter(
            $node->children,
            static fn ($c): bool => $c instanceof Node && $c->name === $name,
        ));
    }

    /** x.name or name as a whole select item: its column is called name, as in SQL. */
    public function writtenName(Node $item): ?string
    {
        $node = $this->nodes($item)[0] ?? null;

        while ($node !== null && !in_array($node->name, ['column', 'reference'], true)) {
            if ($node->name === 'subqueryValue') {
                return null;
            }

            $children = $this->nodes($node);
            $last = $children[count($children) - 1] ?? null;

            // items[1].price: price
            if ($last?->name === 'dot' && $node->children === $children) {
                return $this->unquote($this->token($last, 'name')->value);
            }

            if (count($children) !== 1 || $node->children !== $children && array_filter($node->children, static fn ($c): bool => $c instanceof Token) !== []) {
                return null; // an operator or a function: no name of its own
            }

            $node = $children[0];
        }

        if ($node === null) {
            return null;
        }

        $members = $this->nodes($node);
        $names = $node->name === 'column' ? $this->tokens($node, 'name') : $this->tokens($members[count($members) - 1] ?? $node, 'name');

        return $names === [] ? null : $this->unquote($names[count($names) - 1]->value);
    }

    /** The name given with AS (or without it) to a select item. */
    public function nameOf(Node $node): ?string
    {
        $names = $this->tokens($node, 'name');

        return isset($names[0]) ? $this->unquote($names[0]->value) : null;
    }

    /** The alias of a source or a target: the name after it, not the table name itself. */
    public function aliasOf(Node $node): ?string
    {
        $names = $this->tokens($node, 'name');
        $first = $node->children[0];
        $alias = $first instanceof Token && $first->name === 'name' ? ($names[1] ?? null) : ($names[0] ?? null);

        return $alias === null ? null : $this->unquote($alias->value);
    }

    /**
     * The names of columns in a list, each once: of two equal ones the database would refuse the statement, and we
     * would keep the last.
     *
     * @param list<Token> $tokens
     * @return list<string>
     */
    public function differentNames(array $tokens): array
    {
        $names = [];

        foreach ($tokens as $token) {
            $name = $this->unquote($token->value);

            if (in_array($name, $names, true)) {
                throw $this->twice($token, $name);
            }

            $names[] = $name;
        }

        return $names;
    }

    public function twice(Node|Token $at, string $name): SyntaxException
    {
        return $this->error($at, sprintf('The column "%s" is given twice.', $name));
    }

    public function unquote(string $name): string
    {
        $first = $name[0] ?? '';

        if ($first === '`') {
            $this->canonical(null, '"name" for a quoted name');
        }

        return $first === '"' || $first === '`'
            ? str_replace($first . $first, $first, substr($name, 1, -1))
            : $name;
    }

    public function checkBindings(Node $root): void
    {
        $unused = array_diff(array_keys($this->bindings), array_keys($this->usedBindings));

        if ($unused !== []) {
            throw $this->error($root, 'Bindings not used in the string: ' . implode(', ', $unused) . '.');
        }
    }

    /** shop.users */
    public function tableInSchema(Node $node): Table
    {
        [$schema, $name] = $this->tokens($node, 'name');

        return new Table($this->unquote($name->value), $this->unquote($schema->value));
    }

    /** Of a statement about it, or of NEXT VALUE FOR. */
    public function sequence(Node $target, ?int $start = null, int $step = 1): Sequence
    {
        $first = $target->children[0];

        if ($first instanceof Token && $first->name === 'object') {
            $object = $this->object($first);

            return $object instanceof Sequence ? $object : throw $this->error($target, 'A sequence is expected here: new Sequence(…) (docs/sequences.md).');
        }

        $names = array_map(fn (Token $t): string => $this->unquote($t->value), $this->tokens($target, 'name'));

        return new Sequence($names[count($names) - 1], $start, $step, count($names) === 2 ? $names[0] : null);
    }

    public function unknownCall(Node $node): SyntaxException
    {
        if (strtolower($this->unquote($this->token($node, 'name')->value)) === 'nextval') {
            return $this->error($node, 'Write NEXT VALUE FOR doc_numbers (one spelling per operation: docs/syntax.md, C5).');
        }

        return $this->error($node, sprintf(
            'There is no %s(…) of %d values here. A function of your database is described, new DbFunction(\'%1$s\', …), and called by the object, {$f}(…) (docs/routines.md).',
            $this->unquote($this->token($node, 'name')->value),
            count($this->nodes($node)),
        ));
    }

    /** What is wrong in a tree without knowing the objects in it. */
    public function refuseUnknownCalls(Node $node): void
    {
        if ($node->name === 'unknownCall') {
            throw $this->unknownCall($node);
        }

        foreach ($this->nodes($node) as $inner) {
            $this->refuseUnknownCalls($inner);
        }
    }

    /** The place of a node is in bytes. */
    public function error(Node|Token|null $at, string $message): SyntaxException
    {
        return SyntaxException::at($this->subject, mb_strlen(substr($this->subject, 0, $at->offset ?? 0)), $message);
    }
}
