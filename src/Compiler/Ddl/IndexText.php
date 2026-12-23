<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\Spelling;

/**
 * An index not yet said as a statement of its own or as a clause of its table.
 *
 * @internal
 */
final readonly class IndexText
{
    /**
     * @param string $kind '', 'UNIQUE', 'FULLTEXT', 'SPATIAL'
     * @param string $of what stands after ON table: (a, b DESC) WHERE …
     * @param list<string> $before statements it is made between
     * @param list<string> $after
     */
    public function __construct(
        private string $kind,
        public string $name,
        public string $of,
        public array $before = [],
        public array $after = [],
    ) {
    }

    /** Before the word INDEX. */
    public function kind(): string
    {
        return $this->kind === '' ? '' : $this->kind . ' ';
    }

    /** In CREATE TABLE, and after ADD in ALTER TABLE. */
    public function clause(Spelling $spelling): string
    {
        return $this->kind() . 'INDEX ' . $spelling->quote($this->name) . ' ' . $this->of;
    }
}
