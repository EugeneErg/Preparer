<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Query\Selection;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Query\SelectQuery;
use InvalidArgumentException;

/**
 * A union of queries (Р5, Р6), or their intersection or difference (docs/queries.md, §2).
 *
 * A column of the whole union takes the value of each part that selects it and NULL elsewhere.
 * A column of one part (part(n)) is that part's value and NULL for rows of other parts.
 *
 * INTERSECT and EXCEPT compare whole rows, so every part selects the same columns (by name, in any
 * order), all of them are always compared, and there are no part columns.
 */
final class Union implements Source
{
    use HasFields;
    use Embeddable;

    /**
     * With their lists.
     *
     * @internal
     * @var list<SelectQuery>
     */
    public readonly array $parts;

    private SetOperator $operator = SetOperator::Union;

    public function __construct(public readonly bool $distinct, Selection ...$parts)
    {
        if (count($parts) < 2) {
            throw new InvalidArgumentException('A union needs at least two parts.');
        }

        $this->parts = array_map(static fn (Selection $part): SelectQuery => $part->query, array_values($parts));
    }

    /** Rows found in every part. $distinct: INTERSECT, otherwise INTERSECT ALL (as many as the fewest part has). */
    public static function intersect(bool $distinct, Selection ...$parts): self
    {
        return self::compared(SetOperator::Intersect, $distinct, ...$parts);
    }

    /** Rows of the first part found in none of the others. $distinct: EXCEPT, otherwise EXCEPT ALL. */
    public static function except(bool $distinct, Selection ...$parts): self
    {
        return self::compared(SetOperator::Except, $distinct, ...$parts);
    }

    /** @internal another object for the same union: a handle of it inside a query copy */
    public function twin(): self
    {
        $twin = new self($this->distinct, ...array_map(static fn (SelectQuery $part): Selection => new Selection($part), $this->parts));
        $twin->operator = $this->operator;

        return $twin;
    }

    public function getOperator(): SetOperator
    {
        return $this->operator;
    }

    /** @return list<string> for INTERSECT / EXCEPT: the columns of every part, in the first part's order */
    public function getColumns(): array
    {
        return array_map('strval', array_keys($this->parts[0]->getSelect()));
    }

    /**
     * Every column, for select(): SELECT * — $q->select($union->all()).
     *
     * @return array<string, AbstractType>
     */
    public function all(): array
    {
        $all = [];

        foreach ($this->parts as $part) {
            foreach ($part->getSelect() as $name => $value) {
                $all[(string) $name] ??= AbstractType::of(new Field($this, (string) $name, $this->typeOf((string) $name)));
            }
        }

        return $all;
    }

    /** What a column is where the parts agree on it; whole and fractional numbers together are numbers. */
    private function typeOf(string $name): SqlType
    {
        $found = null;

        foreach ($this->parts as $part) {
            $value = $part->getSelect()[$name]->expression ?? null;

            if ($value === null || $value instanceof Literal && $value->value === null) {
                continue;
            }

            $type = $value->sqlType();
            $found = match (true) {
                $found === null, $found === $type => $type,
                $found === SqlType::Unknown, $type === SqlType::Unknown => SqlType::Unknown,
                in_array(SqlType::Float, [$found, $type], true) && self::isNumber($found) && self::isNumber($type) => SqlType::Float,
                self::isNumber($found) && self::isNumber($type) => SqlType::Numeric,
                default => SqlType::Unknown,
            };
        }

        return $found ?? SqlType::Unknown;
    }

    private static function isNumber(SqlType $type): bool
    {
        return in_array($type, [SqlType::Integer, SqlType::Numeric, SqlType::Float], true);
    }

    /** @internal the first part's value of a column: what an array, a range or a set there holds */
    public function first(string $name): ?Expression
    {
        foreach ($this->parts as $part) {
            if (isset($part->getSelect()[$name])) {
                return $part->getSelect()[$name]->expression;
            }
        }

        return null;
    }

    /** @param int $number 1-based */
    public function part(int $number): UnionPart
    {
        if ($this->operator !== SetOperator::Union) {
            throw new InvalidArgumentException(sprintf('%s has no part columns: its rows are compared whole.', $this->operator->value));
        }

        if (!isset($this->parts[$number - 1])) {
            throw new InvalidArgumentException(sprintf('The union has no part %d.', $number));
        }

        return new UnionPart($this, $number);
    }

    protected function field(string $name, SqlType $type): Field
    {
        if ($this->operator !== SetOperator::Union && !in_array($name, $this->getColumns(), true)) {
            throw new InvalidArgumentException(sprintf('The parts of %s select no column "%s".', $this->operator->value, $name));
        }

        return new Field($this, $name, $type);
    }

    private static function compared(SetOperator $operator, bool $distinct, Selection ...$parts): self
    {
        $union = new self($distinct, ...$parts);
        $union->operator = $operator;
        $columns = $union->getColumns();
        sort($columns);

        foreach ($union->parts as $i => $part) {
            $own = array_map('strval', array_keys($part->getSelect()));
            sort($own);

            if ($columns === [] || $own !== $columns) {
                throw new InvalidArgumentException(sprintf(
                    '%s compares whole rows: part %d selects %s, part 1 %s.',
                    $operator->value,
                    $i + 1,
                    implode(', ', $own) ?: 'nothing',
                    implode(', ', $columns) ?: 'nothing',
                ));
            }
        }

        return $union;
    }
}
