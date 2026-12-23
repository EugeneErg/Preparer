<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Bytes;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function as F;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * A string of PHP next to bytes, or going into a column of them, is bytes itself (docs/bytes.md): each database
 * writes them its own way. Whoever is of a text next to it is not touched.
 *
 * @internal
 */
final class MetBytes
{
    public static function call(Plain\Applied $v): Plain\Applied
    {
        $c = $v->call;

        if ($c instanceof F\RowOrder) {
            return new Plain\Applied($c, array_map(static fn (Plain\Value $pair): Plain\Value => $pair instanceof Plain\Applied ? self::call($pair) : $pair, $v->arguments));
        }

        $peers = $c instanceof F\CaseWhen ? Bytes::results($v->arguments) : $v->arguments;
        $arguments = $v->arguments;

        foreach ($peers as $i => $argument) {
            foreach ($peers as $peer) {
                $arguments[$i] = self::next($arguments[$i], $peer->of);
            }
        }

        return new Plain\Applied($c, array_values($arguments));
    }

    public static function into(ColumnType $type, Plain\Value $value): Plain\Value
    {
        return $type->kind === TypeKind::Bytes ? self::made($value) : $value;
    }

    /** $value next to $peer: bytes when that is. */
    public static function next(Plain\Value $value, Expression $peer): Plain\Value
    {
        if ($value instanceof Plain\Applied && $value->call instanceof F\RowValue && $peer instanceof F\RowValue) {
            $peers = $peer->arguments->toArray();

            return new Plain\Applied($value->call, array_map(
                static fn (Plain\Value $v, int $i): Plain\Value => isset($peers[$i]) ? self::next($v, $peers[$i]) : $v,
                $value->arguments,
                array_keys($value->arguments),
            ));
        }

        return Bytes::of($peer) ? self::made($value) : $value;
    }

    private static function made(Plain\Value $value): Plain\Value
    {
        $of = $value->of;

        return match (true) {
            $value instanceof Plain\Constant && ($of instanceof Literal || $of instanceof Param) && in_array($of->sqlType(), [SqlType::String, SqlType::Unknown], true)
                => new Plain\Constant($of->asBytes()),
            $value instanceof Plain\Applied && $value->call instanceof F\Coalesce => new Plain\Applied($value->call, array_map(self::made(...), $value->arguments)),
            $value instanceof Plain\Applied && $value->call instanceof F\CaseWhen => new Plain\Applied(
                $value->call,
                array_values(array_replace($value->arguments, array_map(self::made(...), Bytes::results($value->arguments)))),
            ),
            default => $value,
        };
    }
}
