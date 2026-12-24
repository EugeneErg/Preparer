<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\SqlType;

/**
 * The steps of a JSON path as they come to a writer: members and indexes are values, [*] is of the path itself.
 *
 * @internal
 */
final readonly class JsonSteps
{
    /**
     * @param list<string> $steps the values as they are written; '' of [*]
     * @param list<SqlType|null> $types a member's, an index's; null — [*]
     */
    private function __construct(public array $steps, public array $types)
    {
    }

    /**
     * @param list<string> $args the JSON, then the steps
     * @param list<SqlType> $types
     * @param array{strict: bool, each?: list<int>} $option
     */
    public static function of(array $args, array $types, array $option): self
    {
        $steps = array_slice($args, 1);
        $types = array_slice($types, 1);

        foreach ($option['each'] ?? [] as $at) {
            array_splice($steps, $at, 0, ['']);
            array_splice($types, $at, 0, [null]);
        }

        return new self($steps, $types);
    }
}
