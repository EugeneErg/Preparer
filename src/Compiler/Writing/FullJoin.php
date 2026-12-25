<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use Closure;
use EugeneErg\Preparer\Compiler\Placement\Repeat;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Exists;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * FULL JOIN where the database has none: an ordinary query → an ordinary query. a FULL JOIN b ON c is
 *
 *     (SELECT … FROM a LEFT JOIN b ON c UNION ALL SELECT NULL, … FROM b WHERE NOT EXISTS (SELECT 1 FROM a WHERE c))
 *
 * and the query reads it instead of the two. Both sides are read twice, so rows that could differ are refused.
 *
 * @internal
 */
final readonly class FullJoin
{
    /** @param Closure(): string $alias a new table alias */
    public function __construct(private Closure $alias)
    {
    }

    public function replace(Plain\Select $s): Plain\Select
    {
        foreach ($s->from as $i => $join) {
            if ($i > 0 && $join->type === JoinType::Full) {
                return $this->replace($this->without($s, $i)); // the next one has this one on its left
            }
        }

        return $s;
    }

    private function without(Plain\Select $s, int $i): Plain\Select
    {
        $left = array_slice($s->from, 0, $i);
        $right = $s->from[$i];
        $this->check($s, $left, $right);
        $place = new Plain\Place(($this->alias)());
        $sides = [];

        foreach ([...$left, $right] as $join) {
            $sides[spl_object_id($join->place)] = $join === $right;
        }

        /** @var array<string, array{string, Plain\Column, bool}> $read what the query reads of them: its name now, whose it is */
        $read = [];
        $rewriting = new Rewriting(static function (Plain\Value $v) use ($sides, $place, &$read): ?Plain\Value {
            if (!$v instanceof Plain\Column || !isset($sides[spl_object_id($v->place)])) {
                return null;
            }

            $kind = $v->of instanceof Field ? $v->of->columnType()?->kind : null;
            // how it is kept is read outside, once; but a SET would come out of UNION as text: its bits go through
            [$in, $out] = $kind === TypeKind::Set ? [$v->kept, null] : [null, $v->kept];
            $read[spl_object_id($v->place) . '.' . $v->name] ??= ['c' . (count($read) + 1), new Plain\Column($v->of, $v->place, $v->name, $in), $sides[spl_object_id($v->place)]];

            return new Plain\Column($v->of, $place, $read[spl_object_id($v->place) . '.' . $v->name][0], $out, $v->text || $kind === TypeKind::Enum);
        });
        $result = clone $s;
        $result->from = array_slice($s->from, $i + 1);
        $result = $rewriting->select($result);

        $matched = new Plain\Select();
        $matched->from = [...$left, new Plain\Join($right->place, $right->source, JoinType::Left, false, $right->on)];
        $unmatched = new Plain\Select();
        $unmatched->from = [new Plain\Join($right->place, $right->source)];
        $unmatched->where = [self::none($left, $right->on)];
        $types = [];

        foreach ($read as [$name, $column, $isRight]) {
            $matched->list[$name] = $column;
            $unmatched->list[$name] = $isRight ? $column : new Plain\Nothing($column->of);
            $types[$name] = $column->of->sqlType();
        }

        array_unshift($result->from, new Plain\Join($place, new Plain\Union(SetOperator::Union, false, [$matched, $unmatched], $types, $read === [])));

        return $result;
    }

    /**
     * NOT EXISTS (SELECT 1 FROM $from WHERE $on)
     *
     * @param list<Plain\Join> $from
     * @param list<Plain\Value> $on
     */
    private static function none(array $from, array $on): Plain\Value
    {
        $rows = new Plain\Select();
        $rows->bare = true;
        $rows->from = $from;
        $rows->where = $on;
        $exists = new Exists(new Rows());

        return new Plain\Applied(new Not($exists), [new Plain\Nested($exists, $rows)]);
    }

    /** @param list<Plain\Join> $left */
    private function check(Plain\Select $s, array $left, Plain\Join $right): void
    {
        if ($right->lateral) {
            throw new PlacementException(PlacementError::LateralNotSupported, 'The subquery has to be LATERAL here.');
        }

        if ($s->lock !== null) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'FOR UPDATE of a FULL JOIN: some of its rows are of one table only.');
        }

        foreach ([...$left, $right] as $join) {
            if (self::differs($join->source) || array_filter($join->on, static fn (Plain\Value $v): bool => self::volatile($v)) !== []) {
                throw new PlacementException(PlacementError::FeatureNotSupported, 'FULL JOIN of rows that could differ when read again (random(), a limit without a full order): MySQL has none, and it is made of two readings.');
            }
        }
    }

    private static function differs(object $source): bool
    {
        return match (true) {
            $source instanceof Table => $source->getSample() !== null,
            $source instanceof Plain\Select => $source->differs,
            $source instanceof Plain\Union => array_filter($source->parts, static fn (Plain\Select $p): bool => $p->differs) !== [],
            $source instanceof Plain\With => $source->once !== true && ($source->body?->differs === true || $source->step?->differs === true),
            $source instanceof Plain\Rows => array_filter(array_merge([], ...$source->rows), static fn (Plain\Value $v): bool => self::volatile($v)) !== [],
            default => false,
        };
    }

    private static function volatile(Plain\Value $value): bool
    {
        $nested = false;
        (new Rewriting(static function (Plain\Value $v) use (&$nested): ?Plain\Value {
            $nested = $nested || $v instanceof Plain\Nested && $v->select->differs;

            return null;
        }))->value($value);

        return $nested || Repeat::volatile($value->of);
    }
}
