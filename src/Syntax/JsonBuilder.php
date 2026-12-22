<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Literal;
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
     * json -> 'key' -> 0 of PostgreSQL. A key that starts with $ looks like MySQL's path, which means another
     * thing there: refused, the key is read by ->get() in objects.
     */
    public function access(Node $node, Scope $scope): Expression
    {
        $parts = $this->tree->nodes($node);
        $value = $this->builder->expressions->expr($parts[0], $scope);

        foreach (array_slice($parts, 1) as $arrow) {
            $operator = $this->tree->token($arrow, 'arrow')->value;
            $step = $this->builder->expressions->expr($this->tree->nodes($arrow)[0], $scope);

            if ($operator !== '->') {
                throw $this->tree->error($arrow, $operator === '->>'
                    ? "->> gives the text of any value, which the databases write differently: JSON_VALUE(json, '\$.key' RETURNING text ERROR ON ERROR)."
                    : "#> and #>> are not supported: json -> 'a' -> 'b', or JSON_VALUE(json, '\$.a.b' RETURNING type ERROR ON ERROR).");
            }

            if (!$step instanceof Literal || !(is_int($step->value) || is_string($step->value))) {
                throw $this->tree->error($arrow, "After -> comes a key in quotes or an index: json -> 'user' -> 0.");
            }

            if (is_string($step->value) && str_starts_with($step->value, '$')) {
                throw $this->tree->error($arrow, "->'\$…' is a key named so in PostgreSQL and a path in MySQL: JSON_VALUE(json, '\$.a' …) reads a path.");
            }

            $value = (new JsonType($this->json($arrow, $value)))->get($step->value)->expression;
        }

        return $value;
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

        $wrapper = $node->get('wrapper');
        $text = $wrapper instanceof Token ? strtolower((string) preg_replace('/\s+/', ' ', trim($wrapper->value))) : 'without wrapper';

        return $this->pathOf($node, $scope)->query(
            match (true) {
                str_starts_with($text, 'without') => \EugeneErg\Preparer\Enum\JsonWrapper::Without,
                str_contains($text, ' conditional') => \EugeneErg\Preparer\Enum\JsonWrapper::Conditional,
                default => \EugeneErg\Preparer\Enum\JsonWrapper::Unconditional,
            },
            nullOnError: str_starts_with(strtolower(trim($onError->value)), 'null'),
        )->expression;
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

    /** The path of JSON_VALUE / JSON_EXISTS, a string of the standard's path language. */
    private function pathOf(Node $node, Scope $scope): JsonPath
    {
        try {
            [$strict, $steps] = JsonPath::parse(str_replace("''", "'", $this->tree->token($node, 'path')->groups['value'] ?? ''));
            $path = (new JsonType($this->json($node, $this->builder->expressions->expr($this->tree->nodes($node)[0], $scope))))->path(...$steps);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }

        return $strict ? $path->strict() : $path;
    }
}
