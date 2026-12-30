<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Query\Shape;
use EugeneErg\Preparer\Compiler\Dialect\PostgresSpelling;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Param;
use Closure;
use LogicException;

/**
 * SQL with placeholders and the values to bind, in order. User values are never inlined.
 * A named parameter (Param) waits for bind(): the SQL can be compiled once and run with new values.
 */
final readonly class CompiledQuery
{
    /**
     * @param list<int|float|string|bool|null|Param> $params
     * @param array<string, SqlType|\EugeneErg\Preparer\Expression\ArrayOf|\EugeneErg\Preparer\Expression\RangeOf|\EugeneErg\Preparer\Schema\ColumnType|\EugeneErg\Preparer\Value\RowsText> $columns what the statement returns (select list or RETURNING): alias => type
     * @param list<string> $statements when the database needs several statements for it (DDL): all of them, in order;
     *        $sql is then them joined by ";\n", for reading
     * @param list<int> $secretParams positions in $params of secret values
     * @param list<string> $secretTexts secret values written into the text (passwords in DDL), as written
     * @param (Closure(int|float|string|bool|null): string)|null $literal how the database writes a value
     * @param bool|null $searchSeesUncommitted a full-text search is in it (docs/search.md): whether it finds rows
     *        not yet committed by the transaction it runs in (MySQL's index does not: compiled outside one it is
     *        refused inside one); null — no search
     * @param string|null $counted the column where the one row of its answer says how many rows are changed; null — the
     *        database says it itself
     */
    public function __construct(
        public string $sql,
        public array $params = [],
        public array $columns = [],
        public array $statements = [],
        public array $secretParams = [],
        public array $secretTexts = [],
        public ?Closure $literal = null,
        public ?bool $searchSeesUncommitted = null,
        public ?string $counted = null,
        /** Its text where a list is waited for: IN (:ids). */
        private ?Template $template = null,
        /** How its rows look: with arrays inside (docs/nested.md). */
        public ?Shape $shape = null,
    ) {
    }

    /**
     * Statements without parameters: of tables, of rights.
     *
     * @param non-empty-list<string> $statements
     * @param list<string> $secretTexts
     * @param (Closure(int|float|string|bool|null): string)|null $literal
     */
    public static function ofStatements(array $statements, array $secretTexts = [], ?Closure $literal = null): self
    {
        return new self(implode(";\n", $statements), statements: count($statements) > 1 ? $statements : [], secretTexts: $secretTexts, literal: $literal);
    }

    /**
     * The statement as one text with its values written in — it can be run again as it is — except
     * secrets, which are '***'. For logs and errors; never runs itself.
     */
    public function printable(): string
    {
        $sql = $this->sql;

        foreach ($this->secretTexts as $text) {
            $sql = str_replace($text, "'***'", $sql);
        }

        if ($this->params === []) {
            return $sql;
        }

        $secret = array_flip($this->secretParams);
        $write = function (int $i) use ($secret): string {
            $value = $this->params[$i] ?? null;

            return match (true) {
                isset($secret[$i]) => "'***'",
                $value instanceof Param => ':' . $value->name,
                // no text of any database has a NUL byte
                is_string($value) && str_contains($value, "\0") => "X'" . bin2hex($value) . "'",
                $this->literal !== null => ($this->literal)($value),
                default => var_export($value, true),
            };
        };
        $next = 0;

        return (string) preg_replace_callback(
            '/\$(\d+)|\?/',
            static function (array $m) use (&$next, $write): string {
                return $write(str_starts_with($m[0], '$') ? (int) substr($m[0], 1) - 1 : $next++);
            },
            $sql,
        );
    }

    /** @return list<string> the statements to run, in order: usually just $sql */
    public function statements(): array
    {
        return $this->statements === [] ? [$this->sql] : $this->statements;
    }

    /** Its text after these words, its own answer not coming: EXPLAIN. */
    public function after(string $words): self
    {
        return new self($words . $this->sql, $this->params, [], [], $this->secretParams, $this->secretTexts, $this->literal, $this->searchSeesUncommitted, template: $this->template?->after($words));
    }

    /** A text of the database with the secret values of this query in it hidden. */
    public function hidden(string $text): string
    {
        foreach ($this->secretParams as $i) {
            $value = $this->params[$i] ?? null;

            if (is_scalar($value) && (string) $value !== '') {
                $value = (string) $value;
                // as the databases write it in a text of SQL, and that once more in JSON
                $written = [$value, str_replace("'", "''", $value), addslashes($value), strtr($value, ['\\' => '\\\\', "'" => "\\'", "\n" => '\n', "\r" => '\r', "\0" => '\0', "\x1a" => '\Z'])];
                $json = array_map(static fn (string $w): string => substr((string) json_encode($w, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1), $written);
                $forms = array_values(array_unique([...$json, ...$written]));
                usort($forms, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
                $text = str_replace($forms, '***', $text);
            }
        }

        return $text;
    }

    /** One of its statements by itself. */
    public function part(string $sql): self
    {
        return new self($sql, secretTexts: $this->secretTexts, literal: $this->literal);
    }

    /**
     * To be sent now: all of its parameters are given.
     *
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $values
     */
    public function ready(array $values, bool $inTransaction): self
    {
        if ($this->searchSeesUncommitted === false && $inTransaction) {
            throw new LogicException('This query was compiled outside a transaction: its full-text search would not find rows the '
                . 'transaction has not committed yet (docs/search.md). Pass the query itself, or compile it inside the transaction.');
        }

        return $values === [] && $this->unbound() === [] ? $this : $this->bind($values);
    }

    /** @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $values name => value; an interval as its months or microseconds */
    public function bind(array $values): self
    {
        if ($this->template !== null) {
            $template = $this->template->of($values, self::checked(...));
            [$sql, $params, $secret] = $template->written();
            $rest = new self($sql, $params, $this->columns, $this->statements, $secret, $this->secretTexts, $this->literal, $this->searchSeesUncommitted, $this->counted, shape: $this->shape);

            return $rest->bind($values);
        }

        $missing = [];
        $params = [];

        foreach ($this->params as $param) {
            if (!$param instanceof Param) {
                $params[] = $param;
            } elseif (array_key_exists($param->name, $values)) {
                if (is_array($values[$param->name])) {
                    throw new LogicException(sprintf('A list is given for :%s, and it is one value there. A list is for IN (:%1$s), $t->id->in(Sql::param(\'%1$s\')).', $param->name));
                }

                $params[] = self::checked($param, $values[$param->name]);
            } else {
                $params[] = $param;
                $missing[$param->name] = $param->name;
            }
        }

        if ($missing !== []) {
            throw new LogicException('No value for: ' . implode(', ', $missing) . '.');
        }

        return new self($this->sql, $params, $this->columns, $this->statements, $this->secretParams, $this->secretTexts, $this->literal, $this->searchSeesUncommitted, $this->counted, shape: $this->shape);
    }

    /** A value of the kind its parameter was declared with (Sql::param('n', SqlType::Integer)): not converted, refused. */
    private static function checked(Param $param, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|null $value): int|float|string|bool|null
    {
        $value = $value instanceof \BackedEnum ? $value->value : $value;

        if ($value instanceof \DateTimeInterface) {
            if ($param->type === SqlType::Time) {
                return $value->format('H:i:s.u');
            }

            $date = new Literal($value);

            return in_array($param->type, [SqlType::DateTime, SqlType::Unknown], true) ? ($param->moment ? $date->instant : ($param->day ? $date->asDay() : $date)->value) : throw new LogicException(sprintf('Parameter :%s is %s, given a date.', $param->name, strtolower($param->type->name)));
        }

        if ($value instanceof \DateInterval) {
            [$family, $value] = \EugeneErg\Preparer\Value\Intervals::of($value);

            if (!in_array($param->type, [$family, SqlType::Unknown], true)) {
                throw new LogicException(sprintf('Parameter :%s is %s, given an interval of %s.', $param->name, strtolower($param->type->name), strtolower($family->name)));
            }

            return $value;
        }

        $fits = $value === null || match ($param->type) {
            SqlType::Integer => is_int($value),
            SqlType::Numeric => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)),
            SqlType::Float => is_int($value) || is_float($value),
            SqlType::Boolean => is_bool($value),
            SqlType::String, SqlType::DateTime, SqlType::Time, SqlType::Json, SqlType::Inet => is_string($value),
            SqlType::Set, SqlType::TextVector, SqlType::Geometry, SqlType::Point, SqlType::SolidPolygon, SqlType::Path, SqlType::Segment, SqlType::Box, SqlType::Circle, SqlType::Line => false,
            SqlType::Months, SqlType::Duration => is_int($value),
            SqlType::Interval => is_string($value) && preg_match('/^-?\d+$/', $value) === 1,
            SqlType::Unknown => true,
            SqlType::Array, SqlType::Range, SqlType::MultiRange => false, // not a parameter: Sql::array() or a PHP list, a Range
        };

        if ($fits && $param->hex && is_string($value)) {
            return PostgresSpelling::hex($value);
        }

        return $fits ? $value : throw new LogicException(sprintf(
            'Parameter :%s is %s, given %s.',
            $param->name,
            strtolower($param->type->name),
            get_debug_type($value),
        ));
    }

    /** @return list<string> names still waiting for bind() */
    public function unbound(): array
    {
        $names = [];

        foreach ($this->params as $param) {
            if ($param instanceof Param) {
                $names[$param->name] = $param->name;
            }
        }

        return array_values($names);
    }
}
