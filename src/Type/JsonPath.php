<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use InvalidArgumentException;

/**
 * An SQL/JSON path of the standard, the part both databases can follow: [lax | strict] $ then members
 * (.name, ."any name") and elements ([0]). Wildcards, filters, last and item methods are refused.
 *
 * @internal
 */
final readonly class JsonPath
{
    /** @param list<string|int> $steps */
    private function __construct(public bool $strict, public array $steps)
    {
    }

    public static function parse(string $path): self
    {
        if (!preg_match('/^\s*(?:(lax|strict)\s+)?\$(.*)$/is', $path, $m)) {
            throw new InvalidArgumentException(sprintf('A JSON path starts with $ (after lax or strict): %s', $path));
        }

        $rest = rtrim($m[2]);
        $steps = [];

        while ($rest !== '') {
            if (preg_match('/^\s*\.\s*([A-Za-z_][A-Za-z0-9_]*)(.*)$/s', $rest, $s)) {
                $steps[] = $s[1];
            } elseif (preg_match('/^\s*\.\s*("(?:[^"\\\\]|\\\\.)*")(.*)$/s', $rest, $s)) {
                $key = json_decode($s[1]);
                $steps[] = is_string($key) ? $key : throw new InvalidArgumentException(sprintf('A key of a JSON path is a JSON string: %s', $s[1]));
            } elseif (preg_match('/^\s*\[\s*(\d+)\s*\](.*)$/s', $rest, $s)) {
                $steps[] = (int) $s[1];
            } else {
                throw new InvalidArgumentException(sprintf(
                    'Only members (.name, ."name") and elements ([0]) are read in a JSON path; wildcards, filters, last and methods are not: %s',
                    $path,
                ));
            }

            $rest = $s[2];
        }

        return new self(strtolower($m[1]) === 'strict', $steps);
    }

    public function __toString(): string
    {
        return ($this->strict ? 'strict' : 'lax') . ' $' . implode('', array_map(
            static fn (string|int $step): string => is_int($step) ? "[$step]" : '.' . json_encode($step, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $this->steps,
        ));
    }
}
