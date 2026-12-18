<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

/**
 * A value that goes to the database as it is but is never printed: a password, a token.
 * Printed queries (CompiledQuery::printable(), QueryException) show it as '***'; so do var_dump and casts.
 */
final readonly class Secret
{
    private function __construct(private string|int $value)
    {
    }

    public static function of(string|int $value): self
    {
        return new self($value);
    }

    /** The value itself: for the compiler, not for logs. */
    public function reveal(): string|int
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return '***';
    }

    /** @return array{value: string} */
    public function __debugInfo(): array
    {
        return ['value' => '***'];
    }
}
