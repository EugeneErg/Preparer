<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\ArrayCall;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Expression\Function\JsonMember;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * What a JSON value is described to hold, Column::json(['name' => Column::text()]), and its members read by that.
 *
 * @internal
 */
final class JsonMembers
{
    /** @return array<string, ColumnType> none — not described */
    public static function of(Expression $json): array
    {
        return self::type($json)->members ?? [];
    }

    /** The member $name of $json, said or counted, as a value of $type. */
    public static function read(Expression $json, string|Expression $name, ColumnType $type): AbstractType
    {
        // a member of a member: one path from the same JSON
        $json = $json instanceof JsonMember ? $json->json : $json;
        $path = $name instanceof Expression ? $name : new Literal($name, SqlType::String);
        $found = $json instanceof Call && $json->fn === Func::JsonGet
            ? new Call(Func::JsonGet, SqlType::Json, null, ...[...$json->arguments->toArray(), $path])
            : new Call(Func::JsonGet, SqlType::Json, null, $json, $path);

        if ($type->kind === TypeKind::Array && $type->element !== null) {
            $of = new ArrayOf($type->element);

            return AbstractType::of(new ArrayCall(Func::ArrayFromJson, $of, $of->option(), new JsonMember(ColumnType::json(), $found)));
        }

        return AbstractType::of(new JsonMember($type, $found));
    }

    /** Whether the array is a list of JSON: what is past its end is NULL, as a member that is not there. */
    public static function isList(Expression $array): bool
    {
        return match (true) {
            $array instanceof ArrayCall => in_array($array->fn, [Func::ArrayFromJson, Func::JsonArrayAt], true),
            $array instanceof Field && $array->source instanceof Unnest => array_filter($array->source->arrays, static fn (Expression $a): bool => !self::isList($a)) === [],
            $array instanceof Field => ($of = $array->madeOf()) !== null && self::isList($of),
            $array instanceof ValueQuery => self::isList($array->value),
            $array instanceof Coalesce => self::isList($array->arguments->toArray()[0]),
            default => false,
        };
    }

    /** What the JSON value is described as; null — it is not. */
    public static function type(Expression $json): ?ColumnType
    {
        return match (true) {
            $json instanceof OfColumn => $json->ofColumn(),
            $json instanceof Field && $json->source instanceof Unnest => $json->source->arrayOf($json->name)?->element,
            $json instanceof Field => $json->columnType() ?? (($of = $json->madeOf()) === null ? null : self::type($of)),
            $json instanceof ValueQuery => self::type($json->value),
            $json instanceof Aggregate\AnyValue => self::type($json->of),
            $json instanceof Excluded => ($json->table->getColumns()[$json->column] ?? null)?->type,
            $json instanceof Coalesce, $json instanceof Call && in_array($json->fn, [Func::JsonSet, Func::JsonMerge, Func::JsonRemove, Func::JsonStripNulls], true) => self::type($json->arguments->toArray()[0]),
            $json instanceof Call && in_array($json->fn, [Func::ArrayAt, Func::JsonArrayAt], true) => ArrayOf::of($json->arguments->toArray()[0])?->element,
            default => null,
        };
    }
}
