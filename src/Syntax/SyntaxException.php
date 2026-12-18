<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use LogicException;
use Throwable;

/** A string that is not valid syntax, or names something that is not there. With line and column. */
final class SyntaxException extends LogicException
{
    public function __construct(
        string $message,
        public readonly int $lineNumber,
        public readonly int $column,
        ?Throwable $previous = null,
    ) {
        parent::__construct(sprintf('%s At line %d, column %d.', $message, $lineNumber, $column), 0, $previous);
    }

    /** @param int $offset in characters */
    public static function at(string $subject, int $offset, string $message): self
    {
        $before = mb_substr($subject, 0, $offset);
        $line = substr_count($before, "\n") + 1;
        $lastBreak = mb_strrpos($before, "\n");
        $column = $lastBreak === false ? $offset + 1 : $offset - $lastBreak;

        return new self($message, $line, $column);
    }
}
