<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Aggregate\Mode;
use EugeneErg\Preparer\Expression\Aggregate\Percentile;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * PERCENTILE_CONT and PERCENTILE_DISC, which MySQL has not: the values of the group in order, joined into a text, and
 * the one at its place taken out of it — so it is an aggregate as any other, in any group (docs/functions.md).
 *
 * @internal
 */
final class MySqlPercentile
{
    /** @param list<string> $order */
    public static function of(Percentile $of, string $value, array $order, ?string $filter): string
    {
        [$text, $read] = $of->continuous ? ["$value + 0e0", static fn (string $v): string => "($v + 0e0)"] : self::form($of->order->value, $value, 'PERCENTILE_DISC');
        $text = $filter === null ? $text : "CASE WHEN $filter THEN $text END";
        $fraction = var_export($of->fraction, true);
        $fraction .= str_contains($fraction, 'E') ? '' : 'e0'; // a double, as PostgreSQL counts
        // a text cut at max_allowed_packet would give another value: said, not given
        $checked = static fn (string $at): string => "CASE WHEN w.n = CHAR_LENGTH(w.t) - CHAR_LENGTH(REPLACE(w.t, ',', '')) + 1 THEN $at"
            . " WHEN w.n > 0 THEN CAST(UUID_TO_BIN(CONCAT('percentile: ', w.n, ' values do not fit max_allowed_packet')) AS SIGNED) END";
        $at = static fn (string $number): string => $read('SUBSTRING_INDEX(SUBSTRING_INDEX(w.t, \',\', ' . $number . "), ',', -1)");

        if ($of->continuous) {
            $place = "$fraction * (w.n - 1)";
            $low = $at($checked("FLOOR($place) + 1"));
            $result = "$low + (" . $at("CEIL($place) + 1") . " - $low) * ($place - FLOOR($place))";
        } else {
            $result = $at($checked("GREATEST(CEIL($fraction * w.n), 1)"));
        }

        return "(SELECT $result FROM (SELECT (SELECT GROUP_CONCAT($text ORDER BY " . implode(', ', $order) . " SEPARATOR ',')) AS t, (SELECT COUNT($text)) AS n) AS w)";
    }

    /**
     * MODE: the same text as a JSON array, equal elements counted; what is given back is taken by its place.
     *
     * @param list<string> $order
     */
    public static function mode(Mode $of, string $value, array $order, ?string $filter): string
    {
        [$text, $read] = self::form($of->order->value, $value, 'MODE');
        $text = $filter === null ? $text : "CASE WHEN $filter THEN $text END";
        // as in of(): a text cut at max_allowed_packet is an error, not another value
        $all = "CASE WHEN w.n = CHAR_LENGTH(w.t) - CHAR_LENGTH(REPLACE(w.t, ',', '')) + 1 AND LENGTH(w.t) + 2 * w.n + 2 < @@max_allowed_packet THEN CONCAT('[\"', REPLACE(w.t, ',', '\",\"'), '\"]')"
            . " WHEN w.n > 0 THEN CONVERT(UUID_TO_BIN(CONCAT('mode: ', w.n, ' values do not fit max_allowed_packet')) USING utf8mb4) END";
        $place = "(SELECT MIN(m.i) FROM JSON_TABLE($all, '$[*]' COLUMNS (i FOR ORDINALITY, v LONGTEXT PATH '$')) AS m GROUP BY m.v ORDER BY COUNT(*) DESC, MIN(m.i) LIMIT 1)";

        return '(SELECT ' . $read("SUBSTRING_INDEX(SUBSTRING_INDEX(w.t, ',', $place), ',', -1)")
            . " FROM (SELECT (SELECT GROUP_CONCAT($text ORDER BY " . implode(', ', $order) . " SEPARATOR ',')) AS t, (SELECT COUNT($text)) AS n) AS w)";
    }

    /** @return array{string, \Closure(string): string} [the value as a text without commas, the text as the value] */
    private static function form(Expression $of, string $value, string $function): array
    {
        $type = $of->sqlType();
        $column = $of instanceof Field ? $of->columnType() : null;
        $cast = static fn (string $to): \Closure => static fn (string $v): string => "CAST($v AS $to)";

        return match ($type) {
            SqlType::Integer, SqlType::Boolean, SqlType::Months, SqlType::Duration => [$value, $cast('SIGNED')],
            SqlType::Interval => [$value, $cast('DECIMAL(65, 0)')],
            SqlType::Numeric => [$value, $cast(MySqlArrays::element($type, $column))],
            SqlType::Float => [$value, static fn (string $v): string => "($v + 0e0)"],
            SqlType::DateTime => ["CAST($value AS CHAR)", $cast($column?->kind === TypeKind::Date ? 'DATE' : 'DATETIME(6)')],
            SqlType::Time => ["CAST($value AS CHAR)", $cast('TIME(6)')],
            SqlType::String => ["HEX(CONVERT($value USING utf8mb4))", static fn (string $v): string => "CONVERT(UNHEX($v) USING utf8mb4) COLLATE utf8mb4_0900_as_cs"],
            SqlType::Unknown => throw new PlacementException(PlacementError::TypeUnknown, "$function is written here through a text, and the type of its value is not known."),
            default => throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('%s of %s.', $function, $type->value)),
        };
    }
}
