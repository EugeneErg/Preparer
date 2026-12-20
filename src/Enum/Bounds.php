<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** Which ends of a range are in it (docs/ranges.md): its value is how PostgreSQL writes it. */
enum Bounds: string
{
    /** [a, b): a in, b not — the default, as PostgreSQL's. */
    case ClosedOpen = '[)';
    /** [a, b]: both in. */
    case Closed = '[]';
    /** (a, b): neither. */
    case Open = '()';
    /** (a, b]: b in, a not. */
    case OpenClosed = '(]';

    public static function of(bool $lowerIn, bool $upperIn): self
    {
        return self::from(($lowerIn ? '[' : '(') . ($upperIn ? ']' : ')'));
    }

    public function lowerIn(): bool
    {
        return $this->value[0] === '[';
    }

    public function upperIn(): bool
    {
        return $this->value[1] === ']';
    }
}
