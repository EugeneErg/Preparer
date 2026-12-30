<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Schema\NamedLock;
use EugeneErg\Preparer\Type\TimeType;
use EugeneErg\Preparer\Expression\Function\NextValue;
use EugeneErg\Preparer\Expression\Function\AtTimeZone;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\Language;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Exists;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\AllOf;
use EugeneErg\Preparer\Expression\Function\AnyOf;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\Concat;
use EugeneErg\Preparer\Expression\Function\Divide;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\Extract;
use EugeneErg\Preparer\Expression\Function\Minus;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Expression\Function\Plus;
use EugeneErg\Preparer\Expression\Function\Times;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Moment;
use EugeneErg\Preparer\Expression\Number;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\InetType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\RangeType;
use EugeneErg\Preparer\Type\StringType;

/**
 * A value or a condition: hands each kind to who reads it, and counts.
 *
 * @internal
 */
final class ExpressionBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    public function condition(Node $node, Scope $scope): BooleanType
    {
        return new BooleanType($this->expr($this->tree->nodes($node)[0], $scope));
    }

    public function expr(Node $node, Scope $scope): Expression
    {
        $parts = $this->tree->nodes($node);

        return match ($node->name) {
            'or' => count($parts) === 1 ? $this->expr($parts[0], $scope) : new AnyOf(...$this->builder->comparisons->each($parts, $scope)),
            'and' => count($parts) === 1 ? $this->expr($parts[0], $scope) : new AllOf(...$this->builder->comparisons->each($parts, $scope)),
            'not' => count($this->tree->tokens($node, 'negate')) % 2 === 1 ? new Not($this->expr($parts[0], $scope)) : $this->expr($parts[0], $scope),
            'compare' => $this->builder->comparisons->compare($node, $scope),
            'bits' => $this->builder->bits->bits($node, $scope),
            'bitNot' => $this->builder->bits->not($node, $scope),
            'sum', 'product' => $this->arithmetic($node, $scope),
            'jsonBuild' => $this->builder->json->build($node, $scope),
            'jsonValue' => $this->builder->json->jsonValue($node, $scope),
            'jsonQuery' => $this->builder->json->jsonQuery($node, $scope),
            'trimFrom' => $this->builder->functions->trimFrom($node, $scope),
            'regexFunction' => $this->builder->functions->regexFunction($node, $scope),
            'jsonExists' => $this->builder->json->jsonExists($node, $scope),
            'jsonRemove' => $this->builder->json->jsonRemove($node, $scope),
            'jsonRefused' => throw $this->tree->error($node, match (strtolower($this->tree->token($node, 'function')->value)) {
                'json_contains' => "JSON_CONTAINS is MySQL's: compare as JSON, x -> 'tags' = CAST('[1, 2]' AS jsonb).",
                default => "JSON_VALUE(json, '\$.a.b' RETURNING type ERROR ON ERROR) reads a scalar, json -> 'a' -> 'b' a part of JSON.",
            }),
            'unary' => $this->unary($node, $parts, $scope),
            'paren' => $this->expr($parts[0], $scope),
            'row' => throw $this->tree->error($node, '(a, b) is compared: =, <>, <, <=, >, >=, IN. It is no value by itself.'),
            'exists' => $this->exists($node, $scope),
            'rowsCall' => $this->builder->calls->rowsCall($node, $scope),
            'window' => $this->builder->calls->window($node, $scope),
            'moment' => $this->moment($node),
            'bytes' => $this->bytes($node),
            'call' => $this->builder->calls->call($node, $scope),
            'cast' => $this->builder->casts->cast($node, $scope),
            'position' => new Call(Func::Position, SqlType::Integer, null, ...$this->builder->comparisons->each($parts, $scope)),
            'overlay' => $this->builder->functions->text($node, 'overlay', $this->builder->comparisons->each($parts, $scope)),
            'substringFrom' => new Call(Func::Substring, SqlType::String, null, ...$this->builder->comparisons->each($parts, $scope)),
            'timestampdiff' => $this->tree->native ? $this->builder->functions->diff($node, strtolower($this->tree->token($node, 'unit')->value), $this->expr($parts[1], $scope), $this->expr($parts[0], $scope))
                : throw $this->tree->error($node, "Write date_diff('unit', from, to) (one spelling per operation: docs/syntax.md, C5)."),
            'quantified' => throw $this->tree->error($node, sprintf(
                '%s (…) is not supported: write CORRELATE orders o ON …, then o.every(x < o.total) or o.some(x = o.total) — there NULL means no, not unknown.',
                strtoupper($this->tree->token($node, 'quantifier')->value),
            )),
            'subqueryCall' => $this->builder->names->subqueryCall($node, $scope),
            'subqueryValue' => $this->builder->names->subqueryValue($node, $scope),
            'default' => new \EugeneErg\Preparer\Expression\DefaultValue(),
            'interval' => $this->builder->intervals->intervalValue($node, $scope)->expression,
            'array' => $this->builder->arrays->arrayValue($node, $scope),
            'arrayQuery' => $this->builder->arrays->arrayQuery($node, $scope),
            'case' => $this->caseWhen($node, $scope),
            'function' => $this->builder->functions->function($node, $scope),
            'extract' => strtolower($this->tree->token($node, 'part')->value) === 'isodow'
                ? new Call(Func::DayOfWeek, SqlType::Integer, null, $this->expr($parts[0], $scope))
                : new Extract(DatePart::from(strtoupper($this->tree->token($node, 'part')->value)), $this->expr($parts[0], $scope)),
            'namedLock' => $this->namedLock($node),
            'nextValue' => new NextValue($this->tree->sequence($this->tree->first($node, 'ddlTarget'))),
            'userCall' => $this->builder->calls->userCall($node, $scope),
            'unknownCall' => throw $this->tree->unknownCall($node),
            'reference' => $this->builder->names->reference($node, $scope),
            'column' => $this->builder->names->column($node, $scope),
            'param' => $this->tree->param($node),
            'number' => Number::written(trim($node->text)),
            'string' => new Literal(str_replace("''", "'", $this->tree->token($node, 'string')->groups['value'] ?? '')),
            'constant' => match (strtolower(trim($node->text))) {
                'true' => new Literal(true),
                'false' => new Literal(false),
                default => new Literal(null),
            },
            default => throw $this->tree->error($node, 'Unexpected ' . $node->name . '.'),
        };
    }

    private function caseWhen(Node $node, Scope $scope): Expression
    {
        $subject = $this->tree->first($node, 'subject', false);
        $subjectValue = $subject === null ? null : $this->expr($this->tree->nodes($subject)[0], $scope);
        $arguments = [];

        foreach ($this->tree->all($node, 'when') as $when) {
            [$condition, $then] = $this->tree->nodes($when);
            $value = $this->expr($condition, $scope);
            // CASE x WHEN v THEN … is CASE WHEN x = v THEN …
            $arguments[] = $subjectValue === null ? $value : $this->builder->comparisons->comparison($condition, '=', $subjectValue, $value);
            $arguments[] = $this->expr($then, $scope);
        }

        $else = $this->tree->first($node, 'else', false);

        if ($else !== null) {
            $arguments[] = $this->expr($this->tree->nodes($else)[0], $scope);
        }

        return Moment::beside(new CaseWhen(...$arguments));
    }

    /** @param list<Node> $parts */
    private function unary(Node $node, array $parts, Scope $scope): Expression
    {
        $value = $this->expr($parts[0], $scope);

        foreach (array_slice($parts, 1) as $cast) {
            if ($cast->name === 'atTimeZone') {
                $value = $this->atTimeZone($cast, $value, $this->expr($this->tree->nodes($cast)[0], $scope));
                continue;
            }

            if ($cast->name === 'collate') {
                $value = $this->collate($cast, $value);
                continue;
            }

            if ($cast->name === 'arrow') {
                $value = $this->builder->json->arrow($cast, $value, $scope);
                continue;
            }

            if ($cast->name === 'dot') {
                $value = $this->builder->names->memberOf($cast, $value, $this->tree->unquote($this->tree->token($cast, 'name')->value));
                continue;
            }

            if ($cast->name === 'subscript') {
                $value = $this->builder->arrays->array($cast, $value)->at(new NumericType($this->expr($this->tree->nodes($cast)[0], $scope)))->expression;
                continue;
            }

            $this->tree->canonical($cast, 'CAST(x AS type)');
            $type = CastBuilder::typeOfName($this->tree->token($cast, 'type')->value);
            $value = $this->builder->casts->jsonCast($cast, $value, $type) ?? $this->builder->casts->pgCast($value, $type);
        }

        return $node->get('minus') !== null ? self::negate($value) : $value;
    }

    /** COLLATE sv: a language; COLLATE "my_rules": what the database calls so. A database itself writes its names bare. */
    private function collate(Node $node, Expression $value): Expression
    {
        if (!in_array($value->sqlType(), [SqlType::String, SqlType::Unknown], true)) {
            throw $this->tree->error($node, 'COLLATE is of a text.');
        }

        $rules = $this->tree->token($node, 'rules')->value;
        $rules = $this->tree->native || in_array($rules[0], ['"', '`'], true)
            ? $this->tree->unquote($rules)
            : Language::tryFrom(strtolower($rules)) ?? throw $this->tree->error($node, sprintf('"%s" is no language known here, as sv or de: a name your database has is in quotes, COLLATE "%1$s" (docs/functions.md).', $rules));

        return (new StringType($value))->collate($rules)->expression;
    }

    private function atTimeZone(Node $node, Expression $value, Expression $zone): Expression
    {
        if ($value->sqlType() !== SqlType::DateTime && $value->sqlType() !== SqlType::Unknown) {
            throw $this->tree->error($node, 'AT TIME ZONE is of a date and time.');
        }

        try {
            return AtTimeZone::of($value, $zone);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    private static function negate(Expression $value): Expression
    {
        if ($value instanceof Literal && (is_int($value->value) || is_float($value->value))) {
            return new Literal(-$value->value, $value->type);
        }

        if ($value instanceof Literal && is_string($value->value) && is_numeric($value->value)) {
            return new Literal(str_starts_with($value->value, '-') ? substr($value->value, 1) : '-' . $value->value, $value->type);
        }

        return new Minus(new Literal(0), $value);
    }

    private function arithmetic(Node $node, Scope $scope): Expression
    {
        $result = null;
        $op = null;

        foreach ($node->children as $child) {
            if ($child instanceof Token) {
                $op = $child->value;

                if ($op === '%') {
                    $this->tree->canonical($child, 'MOD(a, b)');
                }

                continue;
            }

            $interval = $this->builder->intervals->intervalOf($child);

            // INTERVAL '2' DAY next to a date: a number of that unit; other intervals are values, below
            if ($interval !== null && ($result === null || !in_array($op, ['+', '-'], true) || $interval->get('toUnit') !== null || $this->builder->intervals->intervalAmountIsFraction($interval)
                || in_array($result->sqlType(), [SqlType::Time, SqlType::Months, SqlType::Duration, SqlType::Interval], true))) {
                $interval = null;
            }

            if ($interval !== null) {
                [$amount, $unit] = $this->builder->intervals->interval($interval, $scope, $op === '-');
                $result = new Call(Func::AddInterval, SqlType::DateTime, $unit->value, $result, $amount);
                continue;
            }

            $value = $this->expr($child, $scope);
            if ($result !== null && $op === '||' && ($result->sqlType() === SqlType::Array || $value->sqlType() === SqlType::Array)) {
                $result = $this->builder->arrays->array($child, $result)->concat($this->builder->arrays->array($child, $value))->expression;
                continue;
            }

            // two of JSON are joined as JSON; with a text it would be the text of JSON or JSON of the text
            if ($result !== null && $op === '||' && ($result->sqlType() === SqlType::Json || $value->sqlType() === SqlType::Json)) {
                $result = $result->sqlType() === $value->sqlType()
                    ? (new JsonType($result))->merge(new JsonType($value))->expression
                    : throw $this->tree->error($child, "JSON || JSON joins two of JSON: doc || CAST('{\"a\": 1}' AS json). As texts: CAST(doc AS text) || 'x'.");
                continue;
            }

            // addresses: ip + n, n + ip, ip - n, ip - ip (docs/inet.md)
            if ($result !== null && ($result->sqlType() === SqlType::Inet || $value->sqlType() === SqlType::Inet)) {
                $number = static fn (Expression $e): bool => in_array($e->sqlType(), [SqlType::Integer, SqlType::Numeric], true);
                $result = match (true) {
                    $result->sqlType() === SqlType::Inet && $value->sqlType() === SqlType::Inet && $op === '-' => (new InetType($result))->distance(new InetType($value))->expression,
                    $result->sqlType() === SqlType::Inet && $number($value) && $op === '+' => (new InetType($result))->plus(new NumericType($value))->expression,
                    $result->sqlType() === SqlType::Inet && $number($value) && $op === '-' => (new InetType($result))->minus(new NumericType($value))->expression,
                    $value->sqlType() === SqlType::Inet && $number($result) && $op === '+' => (new InetType($value))->plus(new NumericType($result))->expression,
                    default => throw $this->tree->error($child, 'An address takes + and - of a number, and - of an address (docs/inet.md).'),
                };
                continue;
            }

            // multiranges: + union, * intersection, - difference with a range or a multirange (docs/ranges.md)
            if ($result !== null && ($result->sqlType() === SqlType::MultiRange || $value->sqlType() === SqlType::MultiRange)) {
                $result = $this->builder->functions->multirangeArithmetic($child, (string) $op, $result, $value);
                continue;
            }

            // ranges: + union, * intersection, - difference, as PostgreSQL's (docs/ranges.md)
            if ($result !== null && ($result->sqlType() === SqlType::Range || $value->sqlType() === SqlType::Range)) {
                if ($result->sqlType() !== SqlType::Range || $value->sqlType() !== SqlType::Range || !in_array($op, ['+', '*', '-'], true)) {
                    throw $this->tree->error($child, 'Ranges are joined with ranges: + union, * intersection, - difference (docs/ranges.md).');
                }

                $range = new RangeType($result);
                try {
                    $result = (match ($op) {
                        '+' => $range->union(new RangeType($value)),
                        '*' => $range->intersect(new RangeType($value)),
                        default => $range->minus(new RangeType($value)),
                    })->expression;
                } catch (\InvalidArgumentException $e) {
                    throw $this->tree->error($child, $e->getMessage());
                }
                continue;
            }

            if ($result !== null && $op !== '||') {
                [$result, $value] = $this->numbers($child, $result, $value);
            }

            $result = $result === null ? $value : $this->builder->intervals->intervalArithmetic($child, $result, (string) $op, $value) ?? match ($op) {
                '||' => $this->joined($child, $result, $value),
                '+' => new Plus($result, $value),
                '-' => new Minus($result, $value),
                '*' => new Times($result, $value),
                '%' => new Call(Func::Mod, SqlType::Numeric, null, $result, $value),
                default => new Divide($result, $value),
            };
        }

        return $result ?? throw $this->tree->error($node, 'Empty expression.');
    }

    /** a || b, CONCAT(a, b): NULL if a part is, as in the standard. */
    public function joined(Node $node, Expression ...$parts): Expression
    {
        try {
            return new Concat(...\EugeneErg\Preparer\Expression\Cast::texts(...$parts));
        } catch (\LogicException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /**
     * total > '12.50': a text beside a number is a number; at > :since, a date beside a moment is one.
     *
     * @return array{Expression, Expression}
     */
    public function numbers(Node $node, Expression $a, Expression $b): array
    {
        try {
            return [Moment::met(Number::beside($a, $b), $b), Moment::met(Number::beside($b, $a), $a)];
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    private function exists(Node $node, Scope $scope): Exists
    {
        $first = $node->children[0];

        if ($first instanceof Token) {
            $source = $first->name === 'name' ? $this->builder->names->sourceNamed($node, $this->tree->unquote($first->value), $scope) : $this->builder->names->meant($node, $this->tree->object($first), $scope);
            $query = $source instanceof Source ? $scope->rowsOf($source) : null;

            return $query !== null ? new Exists($query) : throw $this->tree->error($node, 'EXISTS asks of a query or of a source attached by CORRELATE.');
        }

        $written = $this->tree->first($first, 'query');
        $this->tree->withoutList($written);
        $before = $this->builder->queries->existsSelect;
        $this->builder->queries->existsSelect = $this->builder->queries->simple($written);
        $this->builder->queries->namelessSelect = $this->tree->nodes($written)[0];

        try {
            $query = $this->builder->queries->query($written, $scope);
        } finally {
            $this->builder->queries->existsSelect = $before;
        }

        return new Exists($this->builder->queries->asQuery($query));
    }

    /** DATE '…', TIMESTAMP '…', TIME '…': of the type it says, whatever it is compared with; a wrong one is said here. */
    private function moment(Node $node): Expression
    {
        $text = $this->tree->token($node, 'text');
        $kind = strtolower($text->groups['kind']);
        $date = $kind === 'date';
        $value = trim($text->groups['value']);

        if ($kind === 'time') {
            try {
                return new Literal(TimeType::text($value), SqlType::Time, written: 'time');
            } catch (\InvalidArgumentException $e) {
                throw $this->tree->error($text, $e->getMessage());
            }
        }

        $form = $date ? '/^(\\d{4})-(\\d\\d)-(\\d\\d)$/D' : '/^(\\d{4})-(\\d\\d)-(\\d\\d) ([01]\\d|2[0-3]):[0-5]\\d:[0-5]\\d(?:\\.\\d{1,6})?(?: ?[+-]\\d\\d:\\d\\d)?$/D';

        if (preg_match($form, $value, $m) !== 1) {
            throw $this->tree->error($text, $date ? "A date is written DATE '2026-01-31'." : "A moment is written TIMESTAMP '2026-01-31 10:20:30', with a part of a second and a zone if need be: '2026-01-31 10:20:30.5+02:00'.");
        }

        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw $this->tree->error($text, sprintf('There is no such day: %s.', substr($value, 0, 10)));
        }

        // with a zone — a moment, in a session of any; without — what is written
        return preg_match('/[+-]\\d\\d:\\d\\d$/D', $value) === 1 && !$date
            ? (new Literal(new \DateTimeImmutable($value)))->asMoment()
            : new Literal($value, SqlType::DateTime, written: $date ? 'date' : 'timestamp');
    }

    private function bytes(Node $node): Literal
    {
        $text = $this->tree->token($node, 'text');
        $hex = (string) preg_replace('/\s+/', '', $text->groups['hex']);

        return preg_match('/^([0-9a-f]{2})*$/iD', $hex) === 1
            ? new Literal((string) hex2bin($hex), SqlType::String, bytes: true)
            : throw $this->tree->error($text, "Bytes are written X'00ff': two digits, 0 to f, for each.");
    }

    /** GET_LOCK('report', 5), RELEASE_LOCK('report'); -1 is to wait as long as it takes, as in MySQL. */
    private function namedLock(Node $node): Expression
    {
        $of = $node->children[1] ?? null;
        $name = match (true) {
            $of instanceof Token => $this->tree->object($of),
            $of instanceof Node && $of->name === 'param' => ($given = $this->tree->param($of)) instanceof Literal ? $given->value : throw $this->tree->error($of, 'The name of a lock is given with the text: Sql::select(…, [\'name\' => …]).'),
            default => str_replace("''", "'", $this->tree->token($this->tree->first($node, 'string'), 'string')->groups['value'] ?? ''),
        };
        $wait = $node->get('wait') === null ? null : (int) $this->tree->token($node, 'wait')->value;
        $take = strtolower(trim($this->tree->token($node, 'word')->value)) === 'get_lock';

        if ($take !== ($wait !== null)) {
            throw $this->tree->error($node, $take ? 'Say how long to wait: GET_LOCK(\'report\', 5), 0 — not to wait, -1 — as long as it takes.' : 'RELEASE_LOCK takes the name alone.');
        }

        try {
            $lock = $name instanceof NamedLock ? $name : (is_string($name) ? new NamedLock($name) : throw $this->tree->error($node, 'The name of a lock is a text.'));

            return ($take ? $lock->take($wait === -1 ? null : $wait) : $lock->release())->expression;
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }
}
