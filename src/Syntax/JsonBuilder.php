<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\JsonWrapper;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Aggregate\JsonArrayAgg;
use EugeneErg\Preparer\Expression\Aggregate\JsonObjectAgg;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\JsonPath;
use EugeneErg\Preparer\Type\JsonType;

/**
 * JSON: ->, JSON_VALUE, JSON_QUERY, JSON_EXISTS.
 *
 * @internal
 */
final class JsonBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    /**
     * json -> 'key' -> 0 of PostgreSQL; the key may be counted, json -> ('price_' || u.lang). A key that starts with $ looks
     * like MySQL's path, which means another thing there: refused, the key is read by ->get() in objects.
     */
    public function arrow(Node $arrow, Expression $value, Scope $scope): Expression
    {
        $operator = $this->tree->token($arrow, 'arrow')->value;

        if ($operator !== '->') {
            throw $this->tree->error($arrow, $operator === '->>'
                ? "->> gives the text of any value, which the databases write differently: JSON_VALUE(json, '\$.key' RETURNING text ERROR ON ERROR)."
                : "#> and #>> are not supported: json -> 'a' -> 'b', or JSON_VALUE(json, '\$.a.b' RETURNING type ERROR ON ERROR).");
        }

        $step = $this->builder->expressions->expr($this->tree->nodes($arrow)[0], $scope);

        if ($step instanceof Literal && is_string($step->value) && str_starts_with($step->value, '$')) {
            throw $this->tree->error($arrow, "->'\$…' is a key named so in PostgreSQL and a path in MySQL: JSON_VALUE(json, '\$.a' …) reads a path.");
        }

        try {
            return (new JsonType($this->json($arrow, $value)))->get(match (true) {
                $step instanceof Literal && (is_int($step->value) || is_string($step->value)) => $step->value,
                default => JsonType::key(AbstractType::of($step)),
            })->expression;
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($arrow, $e->getMessage());
        }
    }

    /** JSON_OBJECT, JSON_ARRAY, JSON_ARRAYAGG, JSON_OBJECTAGG. */
    public function build(Node $node, Scope $scope): Expression
    {
        $function = strtoupper($this->tree->token($node, 'function')->value);
        $object = str_starts_with($function, 'JSON_OBJECT');
        $onNull = $node->get('onNull');
        // the standard's own: an object keeps NULLs, an array leaves them out
        $nulls = $onNull instanceof Token ? stripos($onNull->value, 'null') === 0 : $object;
        $order = $this->tree->first($node, 'order', false);
        $filter = $this->tree->first($node, 'filter', false);
        $items = array_map(fn (Node $item): array => $this->builder->comparisons->each($this->tree->nodes($item), $scope), $this->tree->all($node, 'jsonItem'));

        // 'id', x, 'b', y of MySQL's own
        if ($object && $items !== [] && count($items) % 2 === 0 && array_filter($items, static fn (array $i): bool => count($i) !== 1) === []) {
            $this->tree->canonical($node, $function . "('id' VALUE x, …)");
            $items = array_map(static fn (array $pair): array => [$pair[0][0], $pair[1][0]], array_chunk($items, 2));
        }

        foreach ($items as $item) {
            if (count($item) !== ($object ? 2 : 1)) {
                throw $this->tree->error($node, $object ? $function . " takes keys and values: 'id' VALUE x." : $function . ' takes values, without keys.');
            }
        }

        if (!str_ends_with($function, 'AGG')) {
            return $this->built($node, $object, $nulls, $items, $order ?? $filter);
        }

        $query = $scope->query ?? throw $this->tree->error($node, 'An aggregate without a query here.');
        $filter = $filter === null ? null : $this->builder->expressions->expr($this->tree->nodes($filter)[0], $scope);

        if (count($items) !== 1) {
            throw $this->tree->error($node, $function . ' takes one value.');
        }

        if ($object) {
            return $order === null && $nulls && isset($items[0][1])
                ? new JsonObjectAgg($query, $items[0][0], $items[0][1], $filter)
                : throw $this->tree->error($node, 'JSON_OBJECTAGG has no order and keeps NULLs: FILTER (WHERE x IS NOT NULL) leaves them out.');
        }

        return new JsonArrayAgg($query, $items[0][0], $order === null ? [] : $this->builder->calls->orderItems($order, $scope), $nulls, $filter);
    }

    /** @param list<list<Expression>> $items */
    private function built(Node $node, bool $object, bool $nulls, array $items, ?Node $extra): Expression
    {
        if ($extra !== null) {
            throw $this->tree->error($extra, 'ORDER BY and FILTER are for JSON_ARRAYAGG and JSON_OBJECTAGG.');
        }

        $keys = [];

        foreach ($object ? $items : [] as [$key]) {
            $name = $key instanceof Literal && (is_string($key->value) || is_int($key->value)) ? (string) $key->value : throw $this->tree->error($node, "A key of JSON_OBJECT is a text: 'id' VALUE x. Keys of rows — JSON_OBJECTAGG(k VALUE x).");

            if (isset($keys[$name])) {
                throw $this->tree->error($node, sprintf('The key "%s" is given twice.', $name));
            }

            $keys[$name] = true;
        }

        return new Call($object ? Func::JsonObject : Func::JsonArray, SqlType::Json, $nulls ? null : 'absent', ...array_merge([], ...$items));
    }

    /** The value as JSON: JSON stays, a column of unknown type is read as JSON; text needs CAST(x AS jsonb). */
    public function json(Node $node, Expression $value): Expression
    {
        return match ($value->sqlType()) {
            SqlType::Json => $value,
            SqlType::Unknown => new Call(Func::Cast, SqlType::Json, SqlType::Json->value, $value),
            default => throw $this->tree->error($node, 'This is not JSON: text is read as JSON by CAST(x AS jsonb).'),
        };
    }

    /** JSON_VALUE of the standard; ON ERROR is written: the standard's default is NULL, ours would be an error. */
    public function jsonValue(Node $node, Scope $scope): Expression
    {
        $onEmpty = $node->get('onEmpty');

        if ($onEmpty instanceof Token && !preg_match('/^null\b/i', trim($onEmpty->value))) {
            throw $this->tree->error($node, 'Only NULL ON EMPTY (the default) is supported: no value at the path is NULL.');
        }

        $onError = $node->get('onError');

        if (!$onError instanceof Token || preg_match('/^default\b/i', trim($onError->value))) {
            throw $this->tree->error($node, 'JSON_VALUE needs ERROR ON ERROR or NULL ON ERROR: the standard\'s default (NULL) would hide what is wrong.');
        }

        $typeToken = $node->get('type');
        $type = $typeToken instanceof Token ? CastBuilder::typeOfName($typeToken->value) : SqlType::String;

        return $this->pathOf($node, $scope)->value(
            $type === SqlType::Unknown ? SqlType::String : $type,
            nullOnError: str_starts_with(strtolower(trim($onError->value)), 'null'),
        )->expression;
    }

    /** JSON_QUERY of the standard; ON ERROR is written, as for JSON_VALUE. */
    public function jsonQuery(Node $node, Scope $scope): Expression
    {
        $onEmpty = $node->get('onEmpty');

        if ($onEmpty instanceof Token && !preg_match('/^null\b/i', trim($onEmpty->value))) {
            throw $this->tree->error($node, 'Only NULL ON EMPTY (the default) is supported: nothing at the path is NULL.');
        }

        $onError = $node->get('onError');

        if (!$onError instanceof Token || !preg_match('/^(?:null|error)\b/i', trim($onError->value))) {
            throw $this->tree->error($node, 'JSON_QUERY needs ERROR ON ERROR or NULL ON ERROR: the standard\'s default (NULL) would hide what is wrong.');
        }

        $quotes = $node->get('quotes');

        if ($quotes instanceof Token && preg_match('/^omit\b/i', trim($quotes->value))) {
            throw $this->tree->error($node, 'OMIT QUOTES gives a string\'s text, not JSON: JSON_VALUE(json, \'$.a\' RETURNING text ERROR ON ERROR).');
        }

        return $this->pathOf($node, $scope)->query(
            $this->wrapper($node),
            nullOnError: str_starts_with(strtolower(trim($onError->value)), 'null'),
        )->expression;
    }

    /** JSON_REMOVE(json, '$.to.zip') of MySQL */
    public function jsonRemove(Node $node, Scope $scope): Expression
    {
        try {
            return $this->pathOf($node, $scope)->removed()->expression;
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** JSON_EXISTS, FALSE ON ERROR — the standard's default, the only one supported. */
    public function jsonExists(Node $node, Scope $scope): Expression
    {
        $onError = $node->get('onError');

        if ($onError instanceof Token && !preg_match('/^false\b/i', trim($onError->value))) {
            throw $this->tree->error($node, 'Only FALSE ON ERROR (the default) is supported in JSON_EXISTS.');
        }

        return $this->pathOf($node, $scope)->exists()->expression;
    }

    /** WITH [CONDITIONAL | UNCONDITIONAL] WRAPPER; without the words, no wrapper. */
    public function wrapper(Node $node): JsonWrapper
    {
        $wrapper = $node->get('wrapper');
        $text = $wrapper instanceof Token ? strtolower((string) preg_replace('/\s+/', ' ', trim($wrapper->value))) : 'without wrapper';

        return match (true) {
            str_starts_with($text, 'without') => JsonWrapper::Without,
            str_contains($text, ' conditional') => JsonWrapper::Conditional,
            default => JsonWrapper::Unconditional,
        };
    }

    /** The path of JSON_VALUE / JSON_EXISTS, a string of the standard's path language. */
    private function pathOf(Node $node, Scope $scope): JsonPath
    {
        return $this->pathFrom($node, new JsonType($this->json($node, $this->builder->expressions->expr($this->tree->nodes($node)[0], $scope))));
    }

    /** The path written in the node, from this value; $member — when none is written, the member of this name. */
    public function pathFrom(Node $node, JsonType $json, ?string $member = null): JsonPath
    {
        if ($member !== null && !$node->get('path') instanceof Token) {
            return $json->path($member);
        }

        try {
            [$strict, $steps] = JsonPath::parse(str_replace("''", "'", $this->tree->token($node, 'path')->groups['value'] ?? ''));
            $path = $json->path(...$steps);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }

        return $strict ? $path->strict() : $path;
    }
}
