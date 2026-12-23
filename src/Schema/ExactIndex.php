<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use Closure;

/**
 * An index whose key in the array is its name in the database, letter for letter: 'ix_old' => Index::exact()->on('phone').
 * For those that are there already and are named otherwise than ours (docs/ddl.md).
 */
final readonly class ExactIndex
{
    /** @internal by Index::exact() */
    public function __construct()
    {
    }

    /** @param string|Closure ...$parts as of Index::on() */
    public function on(string|Closure ...$parts): Index
    {
        return Index::on(...$parts)->exactly();
    }

    /** @param string|Closure ...$parts as of Index::unique() */
    public function unique(string|Closure ...$parts): Index
    {
        return Index::unique(...$parts)->exactly();
    }

    /** @param string|list<string> $columns */
    public function fulltext(string|array $columns, string $language = 'simple'): Index
    {
        return Index::fulltext($columns, $language)->exactly();
    }

    public function spatial(string $column): Index
    {
        return Index::spatial($column)->exactly();
    }

    /** From the exact name to one of ours: 'ix_old' => Index::exact()->rename('phone') makes it users_phone_idx. */
    public function rename(string $name): IndexChange
    {
        return new IndexChange(newName: $name, exact: true);
    }

    public function drop(): IndexDrop
    {
        return new IndexDrop(exact: true);
    }
}
