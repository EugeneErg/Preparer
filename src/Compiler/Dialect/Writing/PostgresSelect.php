<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect\Writing;

/** @internal */
final readonly class PostgresSelect extends StandardSelect
{
    public function select(SelectParts $parts): string
    {
        return $parts->distinctOn === []
            ? parent::select($parts)
            : $this->write($parts, 'DISTINCT ON (' . implode(', ', $parts->distinctOn) . ') ');
    }
}
