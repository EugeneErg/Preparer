<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Source\Table;
use LogicException;
use Throwable;

/**
 * A string that is not valid syntax, or names something that is not there. Says where: the line, the text around the place, and
 * the column — unless an object stands before it, for how long {$users} is in the code nobody knows here.
 */
final class SyntaxException extends LogicException
{
    private const AROUND = 25;

    /** @param int|null $column from 1, in characters; null: after an object in the same line */
    public function __construct(
        /** What is wrong, without the place. */
        public readonly string $reason,
        public readonly int $lineNumber,
        public readonly ?int $column,
        ?Throwable $previous = null,
        /** The line about the place, ▸ before it; texts in quotes are not shown: a password may be one. */
        public readonly string $near = '',
    ) {
        parent::__construct(sprintf('%s At line %d%s%s', $reason, $lineNumber, $column === null ? '' : ', column ' . $column, $near === '' ? '.' : ': ' . $near), 0, $previous);
    }

    /** @param int $offset in characters */
    public static function at(string $subject, int $offset, string $message, ?Throwable $previous = null): self
    {
        // a value begins after the space before it
        $offset += preg_match('/^\s+(?=\S)/u', mb_substr($subject, $offset), $space) === 1 ? mb_strlen($space[0]) : 0;
        $before = mb_substr($subject, 0, $offset);
        $lineStart = mb_strrpos($before, "\n");
        $column = $lineStart === false ? $offset + 1 : $offset - $lineStart;
        $behindObject = preg_match('/' . Registry::pattern() . '/u', $lineStart === false ? $before : mb_substr($before, $lineStart)) === 1;

        return new self($message, substr_count($before, "\n") + 1, $behindObject ? null : $column, $previous, self::near($before, mb_substr($subject, $offset)));
    }

    private static function near(string $before, string $after): string
    {
        $lines = explode("\n", self::shown($before));
        $before = ltrim($lines[count($lines) - 1]);
        $after = rtrim(explode("\n", self::shown($after))[0]);
        $before = mb_strlen($before) > self::AROUND ? '…' . mb_substr($before, -self::AROUND) : $before;
        $after = mb_strlen($after) > self::AROUND ? mb_substr($after, 0, self::AROUND) . '…' : $after;

        return $before . '▸' . $after;
    }

    /** Objects by their names, texts without what is in them. */
    private static function shown(string $sql): string
    {
        $sql = (string) preg_replace("/'(?:[^']|'')*+(?:'|$)/u", "'…'", $sql);

        return (string) preg_replace_callback('/' . Registry::pattern() . '/u', static function (array $token): string {
            $object = Registry::object((int) $token[1]);

            return $object instanceof Table ? '{' . $object->getName() . '}' : '{…}';
        }, $sql);
    }
}
