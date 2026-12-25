<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/**
 * Values as a database writes them in a definition: 'a', 'it''s', 5, NULL, true.
 *
 * @internal
 */
final class BoundList
{
    /** @return list<int|string|bool|null> */
    public static function read(string $written): array
    {
        preg_match_all("/'((?:[^']|'')*)'|([^\\s,']+)/", $written, $m, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        return array_map(static fn (array $v): int|string|bool|null => match (true) {
            $v[1] !== null => str_replace("''", "'", $v[1]),
            strtolower((string) $v[2]) === 'null' => null,
            strtolower((string) $v[2]) === 'true' => true,
            strtolower((string) $v[2]) === 'false' => false,
            preg_match('/^-?\d{1,18}$/D', (string) $v[2]) === 1 => (int) $v[2],
            default => (string) $v[2],
        }, $m);
    }
}
