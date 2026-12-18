<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

/** SQL with placeholders and the values to bind, in order. User values are never inlined. */
final readonly class CompiledQuery
{
    /** @param list<int|float|string|bool|null> $params */
    public function __construct(
        public string $sql,
        public array $params = [],
    ) {
    }
}
