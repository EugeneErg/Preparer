<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\JsonWrapper;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Cast;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Series;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\ArrayType;
use EugeneErg\Preparer\Type\JsonPath;
use EugeneErg\Preparer\Type\JsonType;

/**
 * JSON_TABLE of the standard, by its own definition: the items its path finds are rows — Unnest — and a column is
 * JSON_VALUE, JSON_QUERY or JSON_EXISTS of the item.
 *
 * @internal
 */
final class JsonTableBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    public function table(Node $node, Scope $scope): Rows
    {
        $json = new JsonType($this->builder->json->json($node, $this->builder->expressions->expr($this->tree->nodes($node)[0], $scope)));
        $onError = $node->get('onError');
        $fails = $onError instanceof Token && stripos($onError->value, 'error') === 0;
        $query = new Rows();
        $columns = [];
        $item = Unnest::of($this->items($node, $json));
        $query->from($item);
        $this->columns($this->tree->first($node, 'jsonColumns'), $query, $item, $fails, $columns);

        return $query->listed($columns);
    }

    /**
     * What the path finds: a row for each.
     *
     * @return ArrayType<JsonType>
     */
    private function items(Node $node, JsonType $json): ArrayType
    {
        /** @var ArrayType<JsonType> */
        return $this->builder->json->pathFrom($node, $json)->query(JsonWrapper::Unconditional)->asArray(ColumnType::json());
    }

    /**
     * @param Unnest<JsonType> $item
     * @param array<string, AbstractType> $columns
     */
    private function columns(Node $node, Rows $query, Unnest $item, bool $fails, array &$columns): void
    {
        $nested = $this->tree->all($node, 'jsonNested');
        $below = array_map(fn (Node $n): Unnest => Unnest::of($this->items($n, $item->value())), $nested);
        // one below another: the rows of the first, then those of the second; an item with none below is a row still
        $which = count($below) > 1 ? Series::numbers(1, count($below)) : null;

        if ($which !== null) {
            $query->from($which);
            $none = $which->value()->equals(1);
            $any = null;

            foreach ($nested as $i => $part) {
                $found = $this->builder->json->pathFrom($part, $item->value())->exists()->coalesce(false);
                $none = $none->and($found->not());
                $has = $which->value()->equals($i + 1)->and($found);
                $any = $any === null ? $has : $any->or($has);
            }

            $query->where($any === null ? $none : $any->or($none));
        }

        foreach ($below as $i => $rows) {
            $query->from($rows, $which?->value()->equals($i + 1), JoinType::Left);
        }

        $i = 0;

        foreach ($this->tree->nodes($node) as $column) {
            if ($column->name === 'jsonNested') {
                $this->columns($this->tree->first($column, 'jsonColumns'), $query, $below[$i++], $fails, $columns);

                continue;
            }

            $name = $this->tree->unquote($this->tree->token($column, 'name')->value);

            foreach (array_keys($columns) as $other) {
                if (strtolower((string) $other) === strtolower($name)) {
                    throw $this->tree->error($column, sprintf('Two columns of JSON_TABLE are named "%s".', $name));
                }
            }

            $columns[$name] = $column->name === 'jsonOrdinality' ? $item->ordinality() : $this->column($column, $name, $item->value(), $fails);
        }
    }

    private function column(Node $node, string $name, JsonType $item, bool $fails): AbstractType
    {
        $this->builder->casts->castName($node, '%s');
        $type = $this->builder->casts->castTarget($node);
        $path = $this->builder->json->pathFrom($node, $item, $name);
        $onEmpty = $node->get('onEmpty');
        $onError = $node->get('onError');

        if ($onEmpty instanceof Token && !preg_match('/^null\b/i', trim($onEmpty->value))) {
            throw $this->tree->error($onEmpty, 'Only NULL ON EMPTY (the default) is supported: COALESCE(t.x, 0) where the column is read.');
        }

        if ($node->get('exists') !== null) {
            return $this->exists($node, $path, $type, $onError);
        }

        $null = match (true) {
            !$onError instanceof Token => $fails ? false : null,
            preg_match('/^null\b/i', $onError->value) === 1 => true,
            preg_match('/^error\b/i', $onError->value) === 1 => false,
            default => null,
        } ?? throw $this->tree->error($node, sprintf(
            '"%s" needs ERROR ON ERROR or NULL ON ERROR, or the whole table: COLUMNS (…) ERROR ON ERROR). The standard\'s default (NULL) would hide what is wrong.',
            $name,
        ));

        if ($type->kind === TypeKind::Json) {
            $quotes = $node->get('quotes');

            return $quotes instanceof Token && stripos($quotes->value, 'omit') === 0
                ? throw $this->tree->error($quotes, 'OMIT QUOTES gives a string\'s text, not JSON: a column of text.')
                : $path->query($this->builder->json->wrapper($node), $null);
        }

        if (($extra = $node->get('formatJson') ?? $node->get('wrapper') ?? $node->get('quotes')) !== null) {
            throw $this->tree->error($extra instanceof Token ? $extra : $node, sprintf('Part of JSON is a column of json: %s json …', $name));
        }

        $read = $this->builder->casts->castType($node);
        $whole = !in_array($read, [SqlType::DateTime, SqlType::Time], true) && $node->get('sizes') === null && strtolower($this->tree->token($node, 'type')->value) !== 'smallint';

        if ($null && !$whole) {
            throw $this->tree->error($node, sprintf('NULL ON ERROR is of text, integer, bigint, numeric, double precision and boolean: "%s" is cast after it is read, and fails there.', $name));
        }

        $value = $path->value(in_array($read, [SqlType::DateTime, SqlType::Time], true) ? SqlType::String : $read, $null);

        return $whole ? $value : AbstractType::of(Cast::of($value->expression, $type));
    }

    /** x boolean EXISTS PATH '$.x': whether the path finds anything. */
    private function exists(Node $node, JsonPath $path, ColumnType $type, Node|Token|null $onError): AbstractType
    {
        if ($onError instanceof Token && !preg_match('/^false\b/i', $onError->value)) {
            throw $this->tree->error($onError, 'Only FALSE ON ERROR (the default) is supported with EXISTS.');
        }

        $exists = $path->exists()->coalesce(false);

        return match ($type->kind) {
            TypeKind::Boolean => $exists,
            TypeKind::Integer => AbstractType::of(Cast::of($exists->expression, $type)),
            default => throw $this->tree->error($node, 'EXISTS PATH is a column of boolean, or of integer: 1 and 0.'),
        };
    }
}
