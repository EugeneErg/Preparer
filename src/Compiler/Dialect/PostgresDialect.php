<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\TypeKind;

final class PostgresDialect implements Dialect
{
    use PostgresReading;

    /**
     * @param bool $questionMarks "?" instead of $1, $2…: PDO takes only "?" and numbers them itself
     * @param string $version the server's, for what came later (WITH INHERIT FALSE from 16)
     */
    public function __construct(private readonly bool $questionMarks = false, private readonly string $version = '16.0')
    {
    }

    public function family(): string
    {
        return 'postgres';
    }

    public function atLeast(string $version): bool
    {
        return version_compare($this->version, $version, '>=');
    }

    public function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function placeholder(int $number): string
    {
        return $this->questionMarks ? '?' : '$' . $number;
    }

    public function castType(SqlType $type): string
    {
        if ($type === SqlType::Unknown) {
            throw new PlacementException(PlacementError::TypeUnknown, 'A column of unknown type is cast.');
        }

        return match ($type) {
            SqlType::Integer => 'integer',
            SqlType::Numeric => 'numeric',
            SqlType::Float => 'double precision',
            SqlType::String => 'text',
            SqlType::Boolean => 'boolean',
            SqlType::DateTime => 'timestamp',
            SqlType::Json => 'jsonb',
        };
    }

    public function supportsLateral(): bool
    {
        return true;
    }

    public function supportsJoin(JoinType $type): bool
    {
        return true;
    }

    public function divide(string $left, string $right): string
    {
        return "CAST($left AS numeric) / $right";
    }

    public function length(string $value): string
    {
        return "LENGTH($value)";
    }

    public function concat(array $parts): string
    {
        return implode(' || ', $parts);
    }

    /** EXTRACT gives numeric in PostgreSQL (seconds with fractions): the whole part, as in MySQL. */
    public function extract(DatePart $part, string $value): string
    {
        return "CAST(FLOOR(EXTRACT({$part->value} FROM $value)) AS integer)";
    }

    public function supportsReturning(): bool
    {
        return true;
    }

    public function deleteFrom(string $table, string $alias): string
    {
        return 'DELETE FROM ' . $table . ' AS ' . $alias;
    }

    public function limitOffset(?int $limit, int $offset): string
    {
        return ($limit === null ? '' : ' LIMIT ' . $limit) . ($offset === 0 ? '' : ' OFFSET ' . $offset);
    }

    public function values(array $rows, array $columns): array
    {
        return [
            '(VALUES ' . implode(', ', array_map(static fn (array $r): string => '(' . implode(', ', $r) . ')', $rows)) . ')',
            ' (' . implode(', ', array_map($this->quote(...), $columns)) . ')',
        ];
    }

    public function literal(int|float|string|bool|null $value): string
    {
        return Literals::write($value, static fn (string $s): string => "'" . str_replace("'", "''", $s) . "'");
    }

    public function columnType(ColumnType $type): string
    {
        return match ($type->kind) {
            TypeKind::Integer => match (true) {
                // the nearest type that holds the range; typeCheck() keeps the rest
                $type->bytes === 8 && $type->unsigned => 'numeric(20, 0)',
                $type->bytes === 8 || ($type->bytes === 4 && $type->unsigned) => 'bigint',
                $type->bytes <= 2 && !($type->bytes === 2 && $type->unsigned) => 'smallint',
                default => 'integer',
            },
            TypeKind::Decimal => sprintf('numeric(%d, %d)', $type->precision, $type->scale),
            TypeKind::Float => $type->bytes === 4 ? 'real' : 'double precision',
            TypeKind::String => $this->stringType($type),
            TypeKind::Boolean => 'boolean',
            TypeKind::Date => 'date',
            TypeKind::Time => ($type->fraction === 6 ? 'time' : sprintf('time(%d)', $type->fraction)) . ($type->timeZone ? ' with time zone' : ''),
            TypeKind::DateTime => match (true) {
                $type->fraction === 6 => $type->timeZone ? 'timestamptz' : 'timestamp',
                default => sprintf('timestamp(%d)', $type->fraction) . ($type->timeZone ? ' with time zone' : ''),
            },
            TypeKind::Json => $type->verbatim ? 'json' : 'jsonb',
            TypeKind::Uuid => 'uuid',
            TypeKind::Bytes => 'bytea',
            TypeKind::Year => 'smallint',
            TypeKind::Bits => sprintf('bit(%d)', $type->length),
            TypeKind::Money => 'money',
            TypeKind::Macaddr => 'macaddr',
            TypeKind::Enum => $type->caseInsensitive ? 'citext' : 'text', // the list is a CHECK; the order, array_position()
            TypeKind::Raw => (string) $type->raw,
        };
    }

    /** citext for a case-insensitive string (the extension must be there); accents have no such type. */
    private function stringType(ColumnType $type): string
    {
        if ($type->accentInsensitive) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'A string without regard to accents: PostgreSQL has no such type.');
        }

        return match (true) {
            $type->caseInsensitive => 'citext',
            $type->length === null => 'text', // a limit in bytes is a CHECK
            $type->fixed => sprintf('char(%d)', $type->length),
            default => sprintf('varchar(%d)', $type->length),
        };
    }

    public function readColumn(ColumnType $type, string $sql): string
    {
        return match ($type->kind) {
            TypeKind::Bits => "CAST($sql AS bigint)",
            TypeKind::Money => "CAST($sql AS numeric)", // money's own text depends on the server's locale
            default => $sql,
        };
    }

    public function writeColumn(ColumnType $type, string $sql): string
    {
        return match ($type->kind) {
            TypeKind::Bits => sprintf('CAST(CAST(%s AS bigint) AS bit(%d))', $sql, $type->length),
            TypeKind::Money => "CAST(CAST($sql AS numeric) AS money)",
            default => $sql,
        };
    }

    /** An enum sorts in its list's order: the position in the list. */
    public function enumSort(string $value, array $values): string
    {
        return sprintf('array_position(ARRAY[%s]::text[], (%s)::text)', implode(', ', array_map($this->literal(...), $values)), $value);
    }

    public function typeCheck(ColumnType $type, string $column): ?string
    {
        return match (true) {
            $type->kind === TypeKind::Integer && !in_array([$type->bytes, $type->unsigned], [[2, false], [4, false], [8, false]], true)
                => sprintf('%s BETWEEN %s AND %s', $column, ...$type->range()),
            $type->kind === TypeKind::String && $type->bytes !== null => sprintf('octet_length(%s) <= %d', $column, $type->bytes),
            $type->kind === TypeKind::String && $type->caseInsensitive && $type->length !== null
                => sprintf('char_length(%s) %s %d', $column, $type->fixed ? '=' : '<=', $type->length),
            $type->kind === TypeKind::Year => sprintf('%1$s = 0 OR %1$s BETWEEN 1901 AND 2155', $column),
            $type->kind === TypeKind::Enum => sprintf('%s IN (%s)', $column, implode(', ', array_map($this->literal(...), $type->values))),
            $type->kind === TypeKind::Bytes && $type->length !== null
                => sprintf('octet_length(%s) %s %d', $column, $type->fixed ? '=' : '<=', $type->length),
            default => null,
        };
    }

    public function identityClause(): string
    {
        return 'GENERATED BY DEFAULT AS IDENTITY';
    }

    public function defaultClause(string $value, bool $isLiteral, bool $isNow, ColumnType $type): string
    {
        return 'DEFAULT ' . ($isLiteral || $isNow ? ($isNow ? 'CURRENT_TIMESTAMP' : $value) : '(' . $value . ')');
    }

    public function checkKeyType(ColumnType $type, string $column): void
    {
    }

    public function supports(DdlFeature $feature): bool
    {
        return $feature !== DdlFeature::ReplaceMaterializedView && $feature !== DdlFeature::RenameWithOtherChanges;
    }

    public function truncate(string $table, bool $restartIdentity, bool $cascade): string
    {
        return 'TRUNCATE TABLE ' . $table . ($restartIdentity ? ' RESTART IDENTITY' : ' CONTINUE IDENTITY') . ($cascade ? ' CASCADE' : '');
    }

    public function dropIndex(string $index, string $table, ?string $schema, bool $ifExists): string
    {
        return 'DROP INDEX ' . ($ifExists ? 'IF EXISTS ' : '') . ($schema === null ? '' : $this->quote($schema) . '.') . $this->quote($index);
    }

    public function dropConstraint(Constraint|string $constraint, string $table): string
    {
        return 'DROP CONSTRAINT ' . $this->quote(is_string($constraint) ? $constraint : $constraint->nameIn($table));
    }

    public function alterColumn(string $column, string $definition, string $type, bool $nullable, ?string $default): array
    {
        return [
            "ALTER COLUMN $column TYPE $type",
            "ALTER COLUMN $column " . ($nullable ? 'DROP NOT NULL' : 'SET NOT NULL'),
            "ALTER COLUMN $column " . ($default === null ? 'DROP DEFAULT' : 'SET ' . $default),
        ];
    }

    public function renameTo(string $name, ?string $schema): string
    {
        return $this->quote($name);
    }

    public function withInsideInsert(): bool
    {
        return false;
    }

    public function supportsSetOperator(SetOperator $operator): bool
    {
        return true;
    }

    public function nullSafeEquals(string $left, string $right): string
    {
        return "$left IS NOT DISTINCT FROM $right";
    }

    public function supportsOnConflict(): bool
    {
        return true;
    }

    public function supportsRowAlias(): bool
    {
        return true;
    }

    public function assignsInOrder(): bool
    {
        return false;
    }

    public function supportsLock(LockMode $mode, LockWait $wait): bool
    {
        return true;
    }

    public function computesWithOnce(): bool
    {
        return true;
    }

    public function withMaterialized(bool $once): string
    {
        return $once ? ' MATERIALIZED' : ' NOT MATERIALIZED';
    }

    public function random(): string
    {
        return 'random()';
    }

    public function call(Func $fn, ?string $option, array $args, array $types): string
    {
        $a = $args[0] ?? '';
        $b = $args[1] ?? '';

        return match ($fn) {
            Func::JsonGet => '(' . $a . implode('', array_map(
                static fn (string $step, SqlType $type): string => ' -> CAST(' . $step . ($type === SqlType::Integer ? ' AS integer)' : ' AS text)'),
                array_slice($args, 1),
                array_slice($types, 1),
            )) . ')',
            Func::JsonNumber => self::jsonScalar($a, 'number', "CAST($a AS numeric)", 'numeric'),
            Func::JsonString => self::jsonScalar($a, 'string', "$a #>> '{}'", 'numeric', 'text'),
            Func::JsonBool => self::jsonScalar($a, 'boolean', "CAST($a AS boolean)", 'boolean'),
            Func::JsonKind => "jsonb_typeof($a)",
            // round(double, n) does not exist: by numeric, which rounds halves away from zero as MySQL's DECIMAL does
            Func::Round => count($args) === 1 ? "ROUND($a)" : "ROUND(CAST($a AS numeric), $b)",
            Func::IsNotTrue => "($a) IS NOT TRUE",
            Func::Same => '(' . $this->nullSafeEquals($a, $b) . ')',
            Func::Ilike => "($a ILIKE $b)",
            // the option is 'i' or 'c' (case), for a replacement followed by the replacement in our $1 syntax
            Func::RegexMatch => '(' . $a . ($option === 'i' ? ' ~* ' : ' ~ ') . $b . ')',
            Func::RegexReplace => "REGEXP_REPLACE($a, $b, " . $this->literal(self::replacement(substr((string) $option, 1))) . ", '" . (str_starts_with((string) $option, 'i') ? 'gi' : 'g') . "')",
            // SUBSTRING … FROM gives the first group: the whole pattern is made that group
            Func::RegexSubstr => "SUBSTRING($a FROM " . ($option === 'i' ? "'(?i)(' || " : "'(' || ") . "$b || ')')",
            Func::Cast => ($types[0] ?? null) === SqlType::DateTime && $option === SqlType::String->value
                ? "TO_CHAR($a, 'YYYY-MM-DD HH24:MI:SS')" // Y-m-d H:i:s whatever fractions the column keeps
                : 'CAST(' . $a . ' AS ' . $this->castType(SqlType::from((string) $option)) . ')',
            Func::CurrentDate => 'CURRENT_DATE',
            Func::Position => "POSITION($a IN $b)",
            // SUBSTRING(text, ?, ?) with untyped parameters is the regular-expression form: FROM … FOR … is not
            Func::Substring => "SUBSTRING($a FROM CAST($b AS integer)" . (isset($args[2]) ? ' FOR CAST(' . $args[2] . ' AS integer)' : '') . ')',
            Func::DateTrunc => "DATE_TRUNC('" . $option . "', $a)",
            Func::AddInterval => '(' . $a . ' + ' . $b . " * INTERVAL '" . match ($option) {
                'quarter' => '3 month',
                default => '1 ' . $option,
            } . "')",
            Func::Diff => match ($option) {
                'month', 'quarter', 'year' => WholeMonths::sql(
                    "CAST((EXTRACT(YEAR FROM $a) * 12 + EXTRACT(MONTH FROM $a)) - (EXTRACT(YEAR FROM $b) * 12 + EXTRACT(MONTH FROM $b)) AS integer)",
                    $a,
                    $b,
                    static fn (string $from, string $months): string => "($from + $months * INTERVAL '1 month')",
                    (string) $option,
                    '/',
                ),
                default => "CAST(TRUNC(EXTRACT(EPOCH FROM ($a - $b)) / " . ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800][$option ?? 'second'] . ') AS bigint)',
            },
            Func::DayOfWeek => "CAST(EXTRACT(ISODOW FROM $a) AS integer)",
            default => strtoupper($fn->value) . '(' . implode(', ', $args) . ')',
        };
    }

    public function supportsAggregateFilter(): bool
    {
        return true;
    }

    public function stringAgg(string $value, string $separator, array $order): string
    {
        return 'STRING_AGG(CAST(' . $value . ' AS text), ' . $separator . ($order === [] ? '' : ' ORDER BY ' . implode(', ', $order)) . ')';
    }

    public function boolAggregate(bool $and): string
    {
        return $and ? 'BOOL_AND' : 'BOOL_OR';
    }

    public function longConcatHint(): string
    {
        return '';
    }

    public function supportsGroupingSets(): bool
    {
        return true;
    }

    public function typedValue(string $sql, SqlType $type): string
    {
        return $type === SqlType::DateTime ? "CAST($sql AS timestamp)" : $sql;
    }

    /**
     * The value when it is of $kind, NULL for JSON null; otherwise a cast that fails with the reason in its text
     * (it reads the value, so it is not folded ahead of the WHEN that skips it).
     */
    private static function jsonScalar(string $json, string $kind, string $value, string $failingCast, ?string $type = null): string
    {
        $fail = "CAST('expected a JSON $kind, got ' || jsonb_typeof($json) AS $failingCast)";

        return "CASE jsonb_typeof($json) WHEN '$kind' THEN $value WHEN 'null' THEN NULL ELSE "
            . ($type === null ? $fail : "CAST($fail AS $type)") . ' END';
    }

    /** $1 / $0 / \$ / \\ (ICU, as in MySQL) into PostgreSQL's \1 / \& / $ / \\. */
    private static function replacement(string $text): string
    {
        $out = '';

        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $c = $text[$i];
            $next = $text[$i + 1] ?? '';

            if ($c === '\\' && $next !== '') {
                $out .= $next === '\\' ? '\\\\' : $next;
                $i++;
            } elseif ($c === '$' && ctype_digit($next)) {
                $out .= $next === '0' ? '\\&' : '\\' . $next;
                $i++;
            } else {
                $out .= $c === '\\' ? '\\\\' : $c;
            }
        }

        return $out;
    }
}
