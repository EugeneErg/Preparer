<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\JsonStep;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Literal;
use InvalidArgumentException;

/**
 * A path of the SQL standard over a JSON value: $t->doc->path('user', 'age')->value(SqlType::Integer).
 * Lax by default: a member of an array is the member of each of its elements, [0] of what is not an array is
 * that value, what is missing is no value — so a path may find several values, or none. strict() makes all
 * of that an error (PostgreSQL; E15 in MySQL). Unlike ->get(), which is PostgreSQL's ->.
 */
final readonly class JsonPath
{
    /** @param list<string|int|JsonStep> $steps */
    public function __construct(private Expression $json, private array $steps, private bool $strict = false)
    {
        foreach ($steps as $step) {
            if (is_int($step) && $step < 0) {
                throw new InvalidArgumentException('A JSON index counts from 0.');
            }
        }
    }

    /** @internal the JSON without what stands at this path: names and numbers only */
    public function removed(): JsonType
    {
        $steps = array_values(array_filter($this->steps, static fn (string|int|JsonStep $s): bool => !$s instanceof JsonStep));

        return $steps === [] || count($steps) !== count($this->steps) || $this->strict
            ? throw new InvalidArgumentException("JSON_REMOVE takes one member or element: '\$.to.zip', '\$.tags[0]'.")
            : (new JsonType($this->json))->remove($steps[0], ...array_slice($steps, 1));
    }

    public function strict(): self
    {
        return new self($this->json, $this->steps, true);
    }

    /**
     * JSON_VALUE(json, path RETURNING type ERROR | NULL ON ERROR): the one scalar the path finds, as $type.
     * A string of digits is a number, "true" a boolean, a number has a text; nothing found is NULL, JSON null is NULL.
     * Not one scalar, or what does not convert, fails — or is NULL with $nullOnError.
     *
     * @return ($type is SqlType::Integer|SqlType::Numeric|SqlType::Float ? NumericType : ($type is SqlType::String ? StringType : BooleanType))
     */
    public function value(SqlType $type, bool $nullOnError = false): AbstractType
    {
        if (!in_array($type, [SqlType::Integer, SqlType::Numeric, SqlType::Float, SqlType::String, SqlType::Boolean], true)) {
            throw new InvalidArgumentException('JSON_VALUE returns a number, a string or a boolean.');
        }

        $call = $this->call(Func::JsonValue, $type, ['type' => $type->value, 'null' => $nullOnError]);

        return match ($type) {
            SqlType::Integer, SqlType::Numeric, SqlType::Float => new NumericType($call),
            SqlType::String => new StringType($call),
            default => new BooleanType($call),
        };
    }

    /**
     * JSON_QUERY(json, path wrapper ERROR | NULL ON ERROR): the part of JSON the path finds. Without a wrapper —
     * the one item (an object, an array, a scalar, JSON null), more than one fails; WITH (UNCONDITIONAL)
     * WRAPPER — all the items in an array; WITH CONDITIONAL WRAPPER — one object or array as it is, else in
     * an array. Nothing found is NULL. Errors fail, or are NULL with $nullOnError.
     */
    public function query(\EugeneErg\Preparer\Enum\JsonWrapper $wrapper = \EugeneErg\Preparer\Enum\JsonWrapper::Without, bool $nullOnError = false): JsonType
    {
        return new JsonType($this->call(Func::JsonQuery, SqlType::Json, ['wrapper' => $wrapper->value, 'null' => $nullOnError]));
    }

    /** JSON_EXISTS(json, path): whether the path finds anything; FALSE ON ERROR (a strict path that fails). */
    public function exists(): BooleanType
    {
        return new BooleanType($this->call(Func::JsonExists, SqlType::Boolean, []));
    }

    /**
     * A path as the string syntax writes it: [lax | strict] $ then .name, ."any name", [0], [*].
     * Filters, .*, last and item methods are refused.
     *
     * @internal
     * @return array{bool, list<string|int|JsonStep>} strict, steps
     */
    public static function parse(string $path): array
    {
        if (!preg_match('/^\s*(?:(lax|strict)\s+)?\$(.*)$/is', $path, $m)) {
            throw new InvalidArgumentException(sprintf('A JSON path starts with $ (after lax or strict): %s', $path));
        }

        $rest = rtrim($m[2]);
        $steps = [];

        while ($rest !== '') {
            if (preg_match('/^\s*\.\s*([A-Za-z_][A-Za-z0-9_]*)(.*)$/s', $rest, $s)) {
                $steps[] = $s[1];
            } elseif (preg_match('/^\s*\.\s*("(?:[^"\\\\]|\\\\.)*")(.*)$/s', $rest, $s)) {
                $key = json_decode($s[1]);
                $steps[] = is_string($key) ? $key : throw new InvalidArgumentException(sprintf('A key of a JSON path is a JSON string: %s', $s[1]));
            } elseif (preg_match('/^\s*\[\s*(\d+)\s*\](.*)$/s', $rest, $s)) {
                $steps[] = (int) $s[1];
            } elseif (preg_match('/^\s*\[\s*\*\s*\](.*)$/s', $rest, $s)) {
                $steps[] = JsonStep::Each;
                $s[2] = $s[1];
            } else {
                throw new InvalidArgumentException(sprintf(
                    'Only members (.name, ."name") and elements ([0], [*]) are read in a JSON path; .*, filters, last and methods are not: %s',
                    $path,
                ));
            }

            $rest = $s[2];
        }

        return [strtolower($m[1]) === 'strict', $steps];
    }

    /** @param array<string, mixed> $option */
    private function call(Func $fn, SqlType $type, array $option): Call
    {
        $each = array_keys($this->steps, JsonStep::Each, true);

        return new Call($fn, $type, json_encode(['strict' => $this->strict] + ($each === [] ? [] : ['each' => $each]) + $option, JSON_THROW_ON_ERROR), $this->json, ...array_map(
            static fn (string|int $step): Literal => new Literal($step, is_int($step) ? SqlType::Integer : SqlType::String),
            array_values(array_filter($this->steps, static fn (string|int|JsonStep $s): bool => !$s instanceof JsonStep)),
        ));
    }
}
