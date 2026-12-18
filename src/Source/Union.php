<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Query\SelectQuery;
use InvalidArgumentException;

/**
 * A union of queries (Р5, Р6).
 *
 * A column of the whole union takes the value of each part that selects it and NULL elsewhere.
 * A column of one part (part(n)) is that part's value and NULL for rows of other parts.
 */
final class Union implements Source
{
    use HasFields;
    use Embeddable;

    /** @var list<SelectQuery> */
    public readonly array $parts;

    public function __construct(public readonly bool $distinct, SelectQuery ...$parts)
    {
        if (count($parts) < 2) {
            throw new InvalidArgumentException('A union needs at least two parts.');
        }

        $this->parts = array_values($parts);
    }

    /** @param int $number 1-based */
    public function part(int $number): UnionPart
    {
        if (!isset($this->parts[$number - 1])) {
            throw new InvalidArgumentException(sprintf('The union has no part %d.', $number));
        }

        return new UnionPart($this, $number);
    }

    protected function field(string $name, SqlType $type): Field
    {
        return new Field($this, $name, $type);
    }
}
