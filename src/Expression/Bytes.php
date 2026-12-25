<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Expression\Function\Concat;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * Whether an expression is bytes and not a text: a column of them, a value said to be, what is made of either.
 * A string of PHP is both, so the text met there is written as bytes (docs/bytes.md).
 *
 * @internal
 */
final class Bytes
{
    public static function of(Expression $e): bool
    {
        if ($e instanceof Literal || $e instanceof Param) {
            return $e->bytes;
        }

        $kind = match (true) {
            $e instanceof OfColumn => $e->ofColumn()->kind,
            $e instanceof Field => $e->columnType()?->kind,
            $e instanceof Excluded => ($e->table->getColumns()[$e->column] ?? null)?->type->kind,
            default => null,
        };

        if ($kind !== null) {
            return $kind === TypeKind::Bytes;
        }

        if ($e instanceof Field) {
            $of = $e->madeOf();

            return $of !== null && self::of($of);
        }

        return match (true) {
            $e instanceof CaseWhen => self::any(self::results($e->arguments->toArray())),
            $e instanceof Coalesce, $e instanceof Concat, $e instanceof Call && in_array($e->fn, [Func::Nullif, Func::Greatest, Func::Least], true)
                => self::any($e->arguments->toArray()),
            $e instanceof Call => $e->fn === Func::Decode,
            default => false,
        };
    }

    /**
     * Of WHEN a THEN b … ELSE c, one after another: b, c.
     *
     * @template T
     * @param list<T> $arguments
     * @return array<int, T> by their places
     */
    public static function results(array $arguments): array
    {
        $last = count($arguments) - 1;

        return array_filter($arguments, static fn (int $i): bool => $i % 2 === 1 || $i === $last, ARRAY_FILTER_USE_KEY);
    }

    /** @param array<Expression> $expressions */
    private static function any(array $expressions): bool
    {
        foreach ($expressions as $e) {
            if (self::of($e)) {
                return true;
            }
        }

        return false;
    }
}
