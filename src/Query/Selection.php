<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * SELECT … of the rows of a query: what is run. Made by select() of the query, which stays as it was:
 *
 *     $big = (new SelectQuery())->from($orders)->where($orders->total->greater(100));
 *     $db->fetchAll($big->select(['id' => $orders->id]));
 *
 * It is not a source and not a value: another query reads the rows themselves, from($big) or correlate($big), and takes
 * of them what it needs. A list is given where it is a whole query, of a View or INSERT … SELECT, or where rows meet by
 * their columns: a part of a Union, the steps of a Recursive.
 */
final readonly class Selection implements Statement
{
    use Embeddable;

    /** @internal by select() of a query */
    public function __construct(/** @internal the rows with their list */ public SelectQuery $query)
    {
    }

    /** @return array<string, AbstractType> alias => value */
    public function getSelect(): array
    {
        return $this->query->getSelect();
    }
}
