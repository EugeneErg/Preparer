<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

/**
 * Figures of PostGIS and PostgreSQL's own of a plane (docs/geometry.md).
 *
 * @internal
 */
final class PostgresFigures
{
    /**
     * A function of figures (docs/geometry.md). On the Earth (SRID 4326) PostGIS's geometry measures degrees on
     * a plane: geography measures metres on the ellipsoid, with edges along the Earth, as MySQL does. Where
     * the SRID is known only when run, both, by ST_SRID.
     *
     * @param list<string> $args
     */
    public static function geo(Func $fn, ?string $option, array $args): string
    {
        [$a, $b] = array_pad($args, 2, 'NULL');

        if ($option === 'points') {
            return self::pointCall($fn, $a, $b, $args[2] ?? 'NULL');
        }

        // another dimension than said fails: PostGIS would give NULL for a height, and take a missing one for any
        if ($fn === Func::GeoAs) {
            return "CASE WHEN ST_Zmflag($a) = " . ['XY' => 0, 'XYM' => 1, 'XYZ' => 2, 'XYZM' => 3][(string) $option]
                . " THEN $a ELSE CAST('not a figure $option: ' || ST_AsEWKT($a) AS geometry) END";
        }

        if ($fn === Func::GeoFlat) {
            return "ST_Force2D($a)";
        }

        if ($fn === Func::GeoDistance3d) {
            $distance = "ST_3DDistance($a, $b)";

            return $option === 'plane' ? $distance : "CASE WHEN ST_SRID($a) = 4326 THEN CAST('no distance with a height on the Earth: ' || ST_AsEWKT($a) AS double precision) ELSE $distance END";
        }

        $g = static fn (string $x): string => "CAST($x AS geography)";
        $earth = match ($fn) {
            Func::GeoDistance => "ST_Distance({$g($a)}, {$g($b)})",
            // a sphere of the radius MySQL is given too: the same to a millimetre
            Func::GeoSphereDistance => "ST_Distance({$g($a)}, {$g($b)}, false)",
            Func::GeoArea => "ST_Area({$g($a)})",
            Func::GeoLength => "ST_Length({$g($a)})",
            // ST_Contains has no geography: covered, and not by the boundary alone — the boundary is no inside
            Func::GeoContains => "(ST_Covers({$g($a)}, {$g($b)}) AND NOT ST_Covers({$g("ST_Boundary($a)")}, {$g($b)}))",
            Func::GeoIntersects => "ST_Intersects({$g($a)}, {$g($b)})",
            // a GiST index of the column's geography serves it (spatialIndex)
            Func::GeoWithinDistance => "ST_DWithin({$g($a)}, {$g($b)}, {$args[2]})",
            default => null,
        };
        $plane = match ($fn) {
            Func::GeoDistance => "ST_Distance($a, $b)",
            Func::GeoSphereDistance => null,
            Func::GeoArea => "ST_Area($a)",
            Func::GeoLength => "ST_Length($a)",
            Func::GeoContains => "ST_Contains($a, $b)",
            Func::GeoIntersects => "ST_Intersects($a, $b)",
            Func::GeoWithinDistance => "ST_DWithin($a, $b, {$args[2]})",
            Func::GeoX => "ST_X($a)",
            Func::GeoY => "ST_Y($a)",
            Func::GeoSrid => "ST_SRID($a)",
            Func::GeoZ => "ST_Z($a)",
            Func::GeoM => "ST_M($a)",
            default => throw new \LogicException('Not a function of figures: ' . $fn->value),
        };

        return match (true) {
            $earth === null || $option === 'plane' => $plane ?? throw new PlacementException(PlacementError::FeatureNotSupported, 'sphereDistance() is on the Earth: SRID 4326 (docs/geometry.md).'),
            $option === 'earth' || $plane === null => $earth,
            default => "CASE WHEN ST_SRID($a) = 4326 THEN $earth ELSE $plane END",
        };
    }

    /** A point of a plane or a solid polygon, text in queries, as PostgreSQL's own: a column as it is, for its index to serve. */
    public static function own(string $sql, string $type): string
    {
        return preg_match('/^CAST\(((?:"(?:[^"]|"")+"\.)?"(?:[^"]|"")+") AS text\)$/', $sql, $m) === 1 ? $m[1] : "CAST($sql AS $type)";
    }

    /** A figure of a plane, its text, from its points x y,x y,…: ((x,y),(x,y)) or, of an open path and a segment, [(x,y),(x,y)]. */
    public static function planeValue(string $points, string $kind): string
    {
        // x y,r 0 and a b,c 0 (docs/geometry.md)
        if ($kind === 'circle' || $kind === 'line') {
            return "CAST(CAST(regexp_replace(CAST($points AS text), '^([^ ]+) ([^,]+),([^ ]+) .*$', '" . ($kind === 'circle' ? '<(\\1,\\2),\\3>' : '{\\1,\\2,\\3}') . "') AS $kind) AS text)";
        }

        $round = in_array($kind, ['polygon', 'box', 'closed'], true);
        $text = ($round ? "'(('" : "'[('") . " || replace(replace(CAST($points AS text), ',', '),('), ' ', ',') || " . ($round ? "'))'" : "')]'");

        return match ($kind) {
            'polygon' => "CAST(CAST($text AS polygon) AS text)",
            'box' => "CAST(CAST(CAST($text AS polygon) AS box) AS text)", // around its four corners
            'segment' => "CAST(CAST($text AS lseg) AS text)",
            default => "CAST(CAST($text AS path) AS text)",
        };
    }

    /**
     * Functions of a circle and an endless line, by PostgreSQL's own. Its operators take what is a hair farther
     * (1e-6): they are for a GiST index of circles, the numbers decide.
     *
     * @param list<string> $args
     */
    public static function roundCall(Func $fn, ?string $option, array $args): string
    {
        if ($fn === Func::LineDistance) {
            return '(' . self::own($args[0], 'line') . ' <-> ' . self::own($args[1], 'point') . ')';
        }

        $c = self::own($args[0], 'circle');
        $other = isset($args[1]) ? self::own($args[1], (string) $option) : '';
        $round = $option === 'circle';
        $far = '(' . ($round ? "center($c) <-> center($other)" : "center($c) <-> $other") . ')';
        $circle = static fn (string $radius): string => $round ? "circle(center($other), radius($other) + $radius)" : "circle($other, $radius)";
        $n = 'CAST(' . ($args[2] ?? '0') . ' AS double precision)';

        return match ($fn) {
            Func::CircleCenter => "CAST(center($c) AS text)",
            Func::CircleRadius => "radius($c)",
            Func::CircleArea => "area($c)",
            Func::CircleContains => $round ? "($c @> $other AND $far + radius($other) <= radius($c))" : "($c @> {$circle('0')} AND $far < radius($c))",
            Func::CircleDistance => "GREATEST($far - radius($c)" . ($round ? " - radius($other)" : '') . ', 0)',
            Func::CircleWithin => "($c && {$circle($n)} AND $far <= radius($c) + " . ($round ? "radius($other) + " : '') . "$n)",
            default => throw new \LogicException('Not a function of circles: ' . $fn->value),
        };
    }

    /** PostgreSQL's own polygon, path, lseg or box as a figure of the standard: of the column itself an index serves. */
    public static function figure(string $own, SqlType $type): string
    {
        $as = "CAST($own AS geometry)";

        return match ($type) {
            // PostGIS drops that a path is closed: its first point is made its last
            SqlType::Path => "CASE WHEN isclosed($own) THEN ST_AddPoint($as, ST_StartPoint($as)) ELSE $as END",
            // from its lower left corner counterclockwise, as in MySQL
            SqlType::Box => "ST_Reverse(CAST(CAST($own AS polygon) AS geometry))",
            SqlType::Segment => "ST_MakeLine(CAST(($own)[0] AS geometry), CAST(($own)[1] AS geometry))",
            default => $as,
        };
    }

    /** A function of points of a plane, by PostgreSQL's own point, as the standard says it (docs/geometry.md). */
    public static function pointCall(Func $fn, string $a, string $b, string $distance): string
    {
        [$p, $q] = [self::own($a, 'point'), self::own($b, 'point')];
        $of = static fn (string $value): string => "CASE WHEN $a IS NOT NULL THEN $value END";

        return match ($fn) {
            Func::GeoDistance => "($p <-> $q)",
            // the circle is for a GiST index of the column, a hair wider (its tolerance); the distance decides
            Func::GeoWithinDistance => "($p <@ circle($q, CAST($distance AS double precision)) AND ($p <-> $q) <= $distance)",
            Func::GeoContains, Func::GeoIntersects => "(($p)[0] = ($q)[0] AND ($p)[1] = ($q)[1])",
            Func::GeoX => "($p)[0]",
            Func::GeoY => "($p)[1]",
            Func::GeoArea, Func::GeoLength => $of('CAST(0 AS double precision)'),
            Func::GeoSrid => $of('0'),
            Func::GeoSphereDistance => throw new PlacementException(PlacementError::FeatureNotSupported, 'sphereDistance() is on the Earth: SRID 4326 (docs/geometry.md).'),
            default => throw new \LogicException('Not a function of figures: ' . $fn->value),
        };
    }
}
