<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\ArrayValue;
use EugeneErg\Preparer\Expression\Function\Call;

/**
 * What JSON is made of, as far as the query says it: where are objects, lists and single values. MySQL needs it to ask
 * whether one JSON is inside another (MySqlJson::contains()).
 *
 * @internal
 */
final class JsonShape
{
    public const VALUE = 'value';

    public const LIST = 'list';

    public const OBJECT = 'object';

    /** @return array{string, array<mixed>}|null a kind, and the shapes inside by their names or numbers; null — not known */
    public static function of(Expression $json): ?array
    {
        if ($json instanceof ArrayValue) {
            return self::inside(self::LIST, $json->arguments->toArray());
        }

        if ($json->sqlType() !== SqlType::Json) {
            return $json->sqlType() === SqlType::Array ? null : [self::VALUE, []];
        }

        if (!$json instanceof Call) {
            return null;
        }

        $arguments = $json->arguments->toArray();

        return match ($json->fn) {
            Func::Cast => $arguments[0] instanceof Literal && is_string($arguments[0]->value) && !$arguments[0]->secret ? self::written($arguments[0]->value) : null,
            Func::ArrayToJson => self::of($arguments[0]),
            // a NULL left out is not known before
            Func::JsonArray => $json->option === null ? self::inside(self::LIST, $arguments) : null,
            Func::JsonObject => $json->option === null ? self::object($arguments) : null,
            // the element of a list made of one: how JsonPatch writes a date
            Func::JsonGet => count($arguments) === 2 && $arguments[1] instanceof Literal ? self::part(self::of($arguments[0]), $arguments[1]->value) : null,
            default => null,
        };
    }

    /** @return array{string, array<mixed>}|null */
    private static function written(string $json): ?array
    {
        try {
            return self::decoded(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            return null; // the database says what is wrong with it
        }
    }

    /** @return array{string, array<mixed>} */
    private static function decoded(mixed $value): array
    {
        return match (true) {
            is_array($value) => [self::LIST, array_map(self::decoded(...), $value)],
            is_object($value) => [self::OBJECT, array_map(self::decoded(...), get_object_vars($value))],
            default => [self::VALUE, []],
        };
    }

    /**
     * @param list<Expression> $arguments names and values by turns
     * @return array{string, array<mixed>}|null
     */
    private static function object(array $arguments): ?array
    {
        $members = [];

        foreach (array_chunk($arguments, 2) as $member) {
            if (!$member[0] instanceof Literal || !isset($member[1])) {
                return null;
            }

            $members[(string) $member[0]->value] = $member[1];
        }

        return self::inside(self::OBJECT, $members);
    }

    /**
     * @param array<Expression> $parts
     * @return array{string, array<mixed>}|null
     */
    private static function inside(string $kind, array $parts): ?array
    {
        $shapes = array_map(self::of(...), $parts);

        return in_array(null, $shapes, true) ? null : [$kind, $shapes];
    }

    /**
     * @param array{string, array<mixed>}|null $shape
     * @return array{string, array<mixed>}|null
     */
    private static function part(?array $shape, mixed $name): ?array
    {
        /** @var array{string, array<mixed>}|null */
        return is_int($name) || is_string($name) ? $shape[1][$name] ?? null : null;
    }
}
