<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * CREATE [UNIQUE] INDEX on columns or expressions of the table: [$users->email], [$users->email->lower()];
 * an Order for a descending part: new Order($users->created->expression, true).
 * $where makes it partial (PostgreSQL; MySQL has none — E15). $ifNotExists is PostgreSQL only.
 * $fulltext: for full-text search of one text column (docs/search.md) — PostgreSQL GIN on
 * to_tsvector('simple', column), MySQL FULLTEXT built without stop words; a language ('russian') instead
 * of true: for search($text, 'russian'), PostgreSQL's alone.
 */
final readonly class CreateIndex implements DdlStatement
{
    /** @param non-empty-list<AbstractType|Order> $parts */
    public function __construct(
        public string $name,
        public Table $table,
        public array $parts,
        public bool $unique = false,
        public bool $ifNotExists = false,
        public ?BooleanType $where = null,
        public bool|string $fulltext = false,
        /** For figures (docs/geometry.md): PostgreSQL GiST, MySQL SPATIAL — of one NOT NULL column there. */
        public bool $spatial = false,
        /** Without stopping those who write to the table: CONCURRENTLY, not in a transaction; MySQL's LOCK = NONE. */
        public bool $concurrently = false,
        /** Of a unique one: NULLs are equal there, NULLS NOT DISTINCT; PostgreSQL's from version 15. */
        public bool $nullsEqual = false,
        /** @var list<string> columns kept beside its own: INCLUDE */
        public array $include = [],
        /** For search inside arrays and JSON: USING gin (docs/ddl.md). */
        public bool $gin = false,
    ) {
        if ($gin && ($unique || $include !== [] || $fulltext !== false || $spatial)) {
            throw new InvalidArgumentException('An index of what is inside, gin(), is neither unique, spatial nor full-text, and has no include().');
        }

        if ($include !== [] && ($fulltext !== false || $spatial)) {
            throw new InvalidArgumentException('A full-text or a spatial index has no include().');
        }

        if ($nullsEqual && !$unique) {
            throw new InvalidArgumentException('Whether NULLs are equal is asked of a unique index only.');
        }
    }

    /** The language of a full-text index ('simple' for true), null for another index. */
    public function searchLanguage(): ?string
    {
        return match ($this->fulltext) {
            false => null,
            true => 'simple',
            default => \EugeneErg\Preparer\Expression\TextSearch::language($this->fulltext),
        };
    }
}
