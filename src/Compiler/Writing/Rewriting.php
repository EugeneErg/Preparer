<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use Closure;
use EugeneErg\Preparer\Compiler\Plain;

/**
 * An ordinary query with some of its values replaced, wherever they are: in its lists, its joins, the queries inside.
 *
 * @internal
 */
final readonly class Rewriting
{
    /** @param Closure(Plain\Value): ?Plain\Value $replace what stands instead of a value; null — the same, its parts looked into */
    public function __construct(private Closure $replace)
    {
    }

    public function value(Plain\Value $v): Plain\Value
    {
        return ($this->replace)($v) ?? match (true) {
            $v instanceof Plain\Applied => new Plain\Applied($v->call, $this->all($v->arguments)),
            $v instanceof Plain\Aggregated => new Plain\Aggregated($v->aggregate, $this->maybe($v->value), $this->maybe($v->filter), $this->orders($v->order)),
            $v instanceof Plain\Windowed => new Plain\Windowed($v->function, $this->all($v->arguments), $this->maybe($v->default), $this->all($v->partition), $this->orders($v->order), $this->maybe($v->filter)),
            $v instanceof Plain\ZeroIfNull => new Plain\ZeroIfNull($this->value($v->value)),
            $v instanceof Plain\Typed => new Plain\Typed($this->value($v->value)),
            $v instanceof Plain\Nested => new Plain\Nested($v->of, $this->select($v->select), $this->maybe($v->value)),
            $v instanceof Plain\OfPart => new Plain\OfPart($v->of, $this->column($v->column), $this->column($v->key), $v->part),
            $v instanceof Plain\InSets => new Plain\InSets($v->of, $this->column($v->set), $v->lacking, $this->maybe($v->value)),
            default => $v,
        };
    }

    private function maybe(?Plain\Value $v): ?Plain\Value
    {
        return $v === null ? null : $this->value($v);
    }

    private function column(Plain\Column $c): Plain\Column
    {
        $new = $this->value($c);

        return $new instanceof Plain\Column ? $new : throw new \LogicException('Only a column stands here.');
    }

    /**
     * @param list<Plain\Value> $values
     *
     * @return list<Plain\Value>
     */
    public function all(array $values): array
    {
        return array_map(fn (Plain\Value $v): Plain\Value => $this->value($v), $values);
    }

    /**
     * @param array<string, Plain\Value> $values
     *
     * @return array<string, Plain\Value>
     */
    public function named(array $values): array
    {
        return array_map(fn (Plain\Value $v): Plain\Value => $this->value($v), $values);
    }

    /**
     * @param list<Plain\Order> $orders
     *
     * @return list<Plain\Order>
     */
    public function orders(array $orders): array
    {
        return array_map(fn (Plain\Order $o): Plain\Order => new Plain\Order($this->value($o->value), $o->descending, $o->nulls, $o->lacking), $orders);
    }

    public function select(Plain\Select $s): Plain\Select
    {
        $result = clone $s;
        $result->list = $this->named($s->list);
        $result->from = array_map(fn (Plain\Join $j): Plain\Join => new Plain\Join($j->place, $this->source($j->source), $j->type, $j->lateral, $this->all($j->on)), $s->from);
        [$result->where, $result->groupBy, $result->keys, $result->having] = [$this->all($s->where), $this->all($s->groupBy), $this->all($s->keys), $this->all($s->having)];
        $result->grouping = $s->grouping === null ? null : [$s->grouping[0], array_map(fn (array $set): array => $this->all($set), $s->grouping[1])];
        [$result->orderBy, $result->distinctOn, $result->first] = [$this->orders($s->orderBy), $this->all($s->distinctOn), $this->orders($s->first)];

        return $result;
    }

    /**
     * @template T of object
     *
     * @param T $source
     *
     * @return T
     */
    private function source(object $source): object
    {
        /** @var T */
        return match (true) {
            $source instanceof Plain\Select => $this->select($source),
            $source instanceof Plain\Union => new Plain\Union($source->operator, $source->distinct, array_map(fn (Plain\Select $p): Plain\Select => $this->select($p), $source->parts), $source->columns, $source->numbered),
            $source instanceof Plain\Unnest => new Plain\Unnest($source->of, $this->all($source->arrays)),
            $source instanceof Plain\Series => new Plain\Series($source->of, $this->value($source->from), $this->value($source->to)),
            default => $source,
        };
    }
}
