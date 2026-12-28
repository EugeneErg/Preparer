<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Expression\Bits;
use EugeneErg\Preparer\Expression\DateFormat;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Number;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Type\JsonType;

/**
 * CAST(x AS type), x::type.
 *
 * @internal
 */
final class CastBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    /**
     * x::type. A literal takes the type (PostgreSQL writes defaults and checks so: (0)::numeric,
     * 'a'::character varying); a cast to the type the value has already is dropped; others are casts.
     */
    public function pgCast(Expression $value, SqlType $type): Expression
    {
        if ($value instanceof Literal && !$value->secret) {
            return match (true) {
                $type === SqlType::Unknown || $value->value === null => $value,
                in_array($type, [SqlType::Integer, SqlType::Numeric, SqlType::Float], true) && is_numeric($value->value)
                    => new Literal(match ($type) {
                        SqlType::Integer => (int) $value->value,
                        SqlType::Float => (float) $value->value,
                        default => is_string($value->value) ? Number::of(trim($value->value))->value : $value->value, // numeric: as written
                    }, $type),
                $type === SqlType::Boolean && is_string($value->value) => new Literal(in_array(strtolower($value->value), ['t', 'true', 'y', 'yes', 'on', '1'], true)),
                default => new Literal($value->value, $type),
            };
        }

        return $type === SqlType::Unknown || $value->sqlType() === $type || ($value->sqlType() === SqlType::Unknown && $value instanceof Field)
            ? $value
            : new Call(Func::Cast, $type, $type->value, $value);
    }

    /** CAST(x AS type) by the type's one name; of JSON, as PostgreSQL casts jsonb. */
    public function cast(Node $node, Scope $scope): Expression
    {
        $this->castName($node);
        $value = $this->builder->expressions->expr($this->tree->nodes($node)[0], $scope);
        // MySQL's own bits are unsigned, ours are written as signed there: read back, they are the bits themselves
        if ($this->tree->native && Bits::isBits($value) && strtolower($this->tree->token($node, 'type')->value) === 'signed') {
            return $value;
        }

        $type = $this->castType($node);
        $format = $this->tree->first($node, 'format', false);

        if ($format !== null) {
            return $this->format($node, $format, $value, $type);
        }

        if ($node->get('arrayOf') !== null) {
            $element = match (strtolower((string) preg_replace('/\s+/', ' ', trim($this->tree->token($node, 'type')->value)))) {
                'smallint' => ColumnType::smallInt(),
                'integer', 'int' => ColumnType::integer(),
                'bigint' => ColumnType::bigInt(),
                'numeric', 'decimal' => ColumnType::numeric(),
                'real' => ColumnType::real(),
                'double precision', 'double', 'float' => ColumnType::double(),
                'text', 'varchar', 'char', 'string' => ColumnType::text(),
                'boolean', 'bool' => ColumnType::boolean(),
                'date' => ColumnType::date(),
                'timestamp' => ColumnType::dateTime(),
                'timestamp with time zone' => ColumnType::dateTime(timeZone: true),
                'uuid' => ColumnType::uuid(),
                'time' => ColumnType::time(),
                default => throw $this->tree->error($node, 'An array holds, for now, numbers, strings, booleans, dates, timestamps and uuids (docs/arrays.md).'),
            };

            return $this->builder->arrays->array($node, $value)->cast($element)->expression;
        }

        // dates, intervals… of JSON: refused with a hint of their own
        if ($value->sqlType() === SqlType::Json && !in_array($type, [SqlType::Integer, SqlType::Numeric, SqlType::Float, SqlType::Boolean, SqlType::String, SqlType::Json], true)) {
            $this->jsonCast($node, $value, $type);
        }

        try {
            return \EugeneErg\Preparer\Expression\Cast::of($value, $this->castTarget($node));
        } catch (\EugeneErg\Preparer\Exception\PlacementException $e) {
            throw $e;
        } catch (\LogicException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** CAST(x AS date FORMAT 'DD.MM.YYYY'), CAST(x AS timestamp FORMAT 'DD.MM.YYYY HH24:MI'), the standard's */
    private function read(Node $cast, Node $node, Expression $value): Expression
    {
        try {
            $by = DateFormat::toRead(DateFormat::ofSql(str_replace("''", "'", $this->tree->token($node, 'string')->groups['value'] ?? '')));
            $to = $this->castTarget($cast);

            if ($to->kind === \EugeneErg\Preparer\Schema\TypeKind::Date && DateFormat::hasTime($by)) {
                throw new \InvalidArgumentException('A date has no hours: CAST(x AS timestamp FORMAT …).');
            }

            return \EugeneErg\Preparer\Expression\Cast::of(new \EugeneErg\Preparer\Expression\Function\MomentCall(Func::ParseDate, false, $by, $value), $to);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** CAST(at AS text FORMAT 'DD.MM.YYYY'), the standard's */
    private function format(Node $cast, Node $node, Expression $value, SqlType $type): Expression
    {
        if ($type === SqlType::DateTime && in_array($value->sqlType(), [SqlType::String, SqlType::Unknown], true)) {
            return $this->read($cast, $node, $value);
        }

        if ($type !== SqlType::String || !in_array($value->sqlType(), [SqlType::DateTime, SqlType::Time, SqlType::Unknown], true)) {
            throw $this->tree->error($node, "FORMAT is of a date made a text, CAST(at AS text FORMAT 'DD.MM.YYYY HH24:MI'), or of a text read as a date, CAST(x AS date FORMAT 'DD.MM.YYYY').");
        }

        try {
            $by = DateFormat::ofSql(str_replace("''", "'", $this->tree->token($node, 'string')->groups['value'] ?? ''));

            return new Call(Func::Format, SqlType::String, $value->sqlType() === SqlType::Time ? DateFormat::ofTime($by) : $by, $value);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** The type in full: numeric(10, 2), varchar(20), bigint, date. */
    public function castTarget(Node $node): ColumnType
    {
        $type = strtolower((string) preg_replace('/\s+/', ' ', trim($this->tree->token($node, 'type')->value)));
        $sizes = $node->get('sizes');
        $sizes = $sizes instanceof Token ? array_map(static fn (string $n): int => (int) $n, explode(',', trim($sizes->value, "() \t\n\r"))) : [];

        if (count($sizes) > (['numeric' => 2, 'varchar' => 1, 'timestamp' => 1, 'time' => 1][$type] ?? 0)) {
            throw $this->tree->error($node, 'Sizes go with numeric(10, 2), varchar(20), timestamp(3) and time(3).');
        }

        return match ($type) {
            'smallint' => ColumnType::smallInt(),
            'integer' => ColumnType::integer(),
            'bigint' => ColumnType::bigInt(),
            'numeric' => $sizes === [] ? ColumnType::numeric() : ColumnType::decimal($sizes[0], $sizes[1] ?? 0),
            'double precision' => ColumnType::double(),
            'boolean' => ColumnType::boolean(),
            'date' => ColumnType::date(),
            'time' => ColumnType::time($sizes[0] ?? 6),
            'timestamp' => ColumnType::dateTime(fraction: $sizes[0] ?? 6),
            'json', 'jsonb' => ColumnType::json(),
            'inet' => ColumnType::inet(),
            'point' => ColumnType::point(),
            'geometry' => ColumnType::geometry(),
            default => $sizes === [] ? ColumnType::text() : ColumnType::string($sizes[0]),
        };
    }

    /** Refuses a synonym of a type in CAST(x AS type). */
    public function castName(Node $node, string $example = 'CAST(x AS %s)'): void
    {
        $written = strtolower((string) preg_replace('/\s+/', ' ', trim($this->tree->token($node, 'type')->value)));
        $one = ['int' => 'integer', 'decimal' => 'numeric', 'float' => 'double precision', 'real' => 'double precision',
            'double' => 'double precision', 'string' => 'varchar', 'signed' => 'integer', 'unsigned' => 'integer', 'bool' => 'boolean', 'datetime' => 'timestamp'][$written] ?? null;

        if ($one !== null) {
            $this->tree->canonical($node, sprintf($example, $one));
        }
    }

    /**
     * A cast of JSON as PostgreSQL casts jsonb: ::numeric and ::boolean of a value of that kind (another kind
     * fails), ::integer and ::float through the number, ::text its JSON text; null when the value is not JSON.
     */
    public function jsonCast(Node $node, Expression $value, SqlType $type): ?Expression
    {
        if ($value->sqlType() !== SqlType::Json) {
            return null;
        }

        $json = new JsonType($value);

        return match ($type) {
            SqlType::Numeric => $json->number()->expression,
            SqlType::Integer => $json->number()->toInteger()->expression,
            SqlType::Float => new Call(Func::Cast, SqlType::Float, SqlType::Float->value, $json->number()->expression),
            SqlType::Boolean => $json->bool()->expression,
            SqlType::Json, SqlType::Unknown => $value,
            SqlType::String => new Call(Func::Cast, SqlType::String, SqlType::String->value, $value),
            SqlType::DateTime, SqlType::Time => throw $this->tree->error($node, "JSON has no dates: JSON_VALUE(json, '\$.at' RETURNING text ERROR ON ERROR), then a cast."),
            SqlType::Months, SqlType::Duration, SqlType::Interval => throw $this->tree->error($node, 'JSON has no intervals: read a number by JSON_VALUE, then INTERVAL (n) DAY.'),
            SqlType::Array => throw $this->tree->error($node, 'JSON to an array: not yet (docs/arrays.md).'),
            SqlType::Range, SqlType::MultiRange => throw $this->tree->error($node, 'JSON has no ranges (docs/ranges.md).'),
            SqlType::Set => throw $this->tree->error($node, 'JSON has no sets (docs/set.md).'),
            SqlType::TextVector => throw $this->tree->error($node, 'JSON has no text vectors (docs/search.md).'),
            SqlType::Geometry, SqlType::Point, SqlType::SolidPolygon, SqlType::Path, SqlType::Segment, SqlType::Box, SqlType::Circle, SqlType::Line => throw $this->tree->error($node, 'JSON has no figures: ST_GeomFromGeoJSON comes with the functions (docs/geometry.md).'),
            SqlType::Inet => throw $this->tree->error($node, "JSON has no addresses: JSON_VALUE(json, '\$.ip' RETURNING text ERROR ON ERROR), then CAST(… AS inet)."),
        };
    }

    /** The behaviour of a type named in SQL, either database's spelling. */
    public static function typeOfName(string $name): SqlType
    {
        $name = strtolower((string) preg_replace('/\s+/', ' ', trim((string) preg_replace('/\(.*?\)/', '', $name))));

        return match (true) {
            str_ends_with($name, '[]') => SqlType::Unknown,
            in_array($name, ['smallint', 'integer', 'int', 'bigint', 'int2', 'int4', 'int8', 'tinyint', 'mediumint', 'signed', 'unsigned'], true) => SqlType::Integer,
            in_array($name, ['numeric', 'decimal'], true) => SqlType::Numeric,
            in_array($name, ['real', 'float', 'float4', 'float8', 'double', 'double precision'], true) => SqlType::Float,
            in_array($name, ['boolean', 'bool'], true) => SqlType::Boolean,
            in_array($name, ['date', 'timestamp', 'datetime', 'timestamptz', 'timestamp without time zone', 'timestamp with time zone'], true) => SqlType::DateTime,
            in_array($name, ['json', 'jsonb'], true) => SqlType::Json,
            in_array($name, ['text', 'varchar', 'char', 'character', 'character varying', 'citext', 'string', 'bpchar', 'uuid', 'bytea',
                'time with time zone', 'timetz'], true) => SqlType::String,
            in_array($name, ['time', 'time without time zone'], true) => SqlType::Time,
            default => SqlType::Unknown,
        };
    }

    public function castType(Node $node): SqlType
    {
        $type = strtolower((string) preg_replace('/\s+/', ' ', trim($this->tree->token($node, 'type')->value)));

        return match ($type) {
            'integer', 'int', 'bigint', 'smallint' => SqlType::Integer,
            'numeric', 'decimal' => SqlType::Numeric,
            'float', 'real', 'double', 'double precision' => SqlType::Float,
            'boolean', 'bool' => SqlType::Boolean,
            'timestamp', 'datetime', 'date' => SqlType::DateTime,
            'time' => SqlType::Time,
            'json', 'jsonb' => SqlType::Json,
            'inet' => SqlType::Inet,
            'point' => SqlType::Point,
            'geometry' => SqlType::Geometry,
            'cidr' => throw $this->tree->error($node, 'CAST(x AS inet): a cidr is a column, the address of a network it keeps (docs/inet.md).'),
            default => SqlType::String,
        };
    }
}
