<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use JetBrains\PhpStorm\Language;
use EugeneErg\Preparer\Expression\Function\Widest;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\PegParser\Exceptions\ParseException;
use EugeneErg\PegParser\Parser;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Syntax\Builder;
use EugeneErg\Preparer\Syntax\CastBuilder;
use EugeneErg\Preparer\Syntax\Comments;
use EugeneErg\Preparer\Syntax\SqlGrammar;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Syntax\Tree;
use EugeneErg\Preparer\Type\StringType;
use EugeneErg\Preparer\Type\TimeType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\MomentCall;
use EugeneErg\Preparer\Expression\Function\NewUuid;
use EugeneErg\Preparer\Expression\Function\Random;
use EugeneErg\Preparer\Type\CaseBuilder;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\MixedType;

/**
 * The string syntax (docs/syntax.md): SQL with our objects in it.
 *
 *     Sql::select("SELECT {$users}.name FROM {$users} WHERE {$users}.id = :id", ['id' => $id]);
 *
 * Values never become text. Three ways to give one: bindings as the second argument (:name), the
 * wrapper "{$q($value)}" where $q = new Sql(), or :name left unbound and given later to
 * CompiledQuery::bind() — the compiled SQL can then be reused.
 */
final class Sql
{
    /** "{$q($value)}": the value as a parameter, never as text. */
    public function __invoke(int|float|string|bool|\DateTimeInterface|\BackedEnum|null $value): AbstractType
    {
        return self::value($value);
    }

    /**
     * Typed by the PHP value: a number, a string, a boolean, a date; a list is an array (docs/arrays.md).
     *
     * @param int|float|string|bool|\DateTimeInterface|\BackedEnum|list<mixed>|null $value
     * @return ($value is int|float ? NumericType : ($value is string ? StringType : ($value is bool ? BooleanType
     *     : ($value is \DateTimeInterface ? DateTimeType : ($value is array ? \EugeneErg\Preparer\Type\ArrayType<AbstractType> : AbstractType)))))
     */
    public static function value(int|float|string|bool|\DateTimeInterface|\BackedEnum|array|null $value): AbstractType
    {
        return AbstractType::ofValue($value, true);
    }

    /**
     * ARRAY[a, b, …]: an array of these elements, of the type of the first that has one (a column,
     * an expression), else of the PHP values (docs/arrays.md).
     *
     * @return \EugeneErg\Preparer\Type\ArrayType<AbstractType>
     */
    public static function array(AbstractType|\DateTimeInterface|\DateInterval|int|float|string|bool|\BackedEnum|null ...$elements): \EugeneErg\Preparer\Type\ArrayType
    {
        $elements = array_values($elements);
        $typed = array_values(array_filter($elements, static fn ($e): bool => $e instanceof AbstractType && $e->expression->sqlType() !== SqlType::Unknown));
        $of = $typed === []
            ? \EugeneErg\Preparer\Expression\ArrayOf::ofValues($elements)
            : \EugeneErg\Preparer\Expression\ArrayOf::ofElement($typed[0]->expression)->unlimited();

        return new \EugeneErg\Preparer\Type\ArrayType(\EugeneErg\Preparer\Expression\Function\ArrayValue::ofList(
            array_map(static fn ($e) => $e instanceof AbstractType ? $e->expression : $e, $elements),
            $of,
        ));
    }

    /** (a, b): values compared as one — Sql::row($o->user_id, $o->total)->in([1, 10], [2, 5]), ->greater([$total, $id]). */
    public static function row(AbstractType $first, AbstractType ...$others): \EugeneErg\Preparer\Type\Row
    {
        return new \EugeneErg\Preparer\Type\Row($first, ...array_values($others));
    }

    /** DEFAULT: the column's own value, in set() of INSERT and UPDATE and in Values. */
    public static function default(): AbstractType
    {
        return AbstractType::of(new \EugeneErg\Preparer\Expression\DefaultValue());
    }

    /**
     * A PHP value as JSON: Sql::json(['a' => 1]), Sql::json('a') is the string "a", Sql::json(null) is JSON null.
     *
     * @param array<mixed>|int|float|string|bool|null $value
     */
    public static function json(array|int|float|string|bool|null $value): JsonType
    {
        return new JsonType(new Call(Func::Cast, SqlType::Json, SqlType::Json->value, new Literal(
            json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            SqlType::String,
        )));
    }

    /**
     * JSON_OBJECT of the standard: Sql::jsonObject(['id' => $o->id, 'paid' => true]). NULL is null, or left out with $absent.
     *
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|null> $values
     */
    public static function jsonObject(array $values, bool $absent = false): JsonType
    {
        $arguments = [];

        foreach ($values as $key => $value) {
            array_push($arguments, new Literal((string) $key), ($value instanceof AbstractType ? $value : AbstractType::ofValue($value))->expression);
        }

        return new JsonType(new Call(Func::JsonObject, SqlType::Json, $absent ? 'absent' : null, ...$arguments));
    }

    /**
     * JSON_ARRAY of the standard: Sql::jsonArray([$o->id, 'a']). NULL is left out, or null with $nulls.
     *
     * @param list<AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|null> $values
     */
    public static function jsonArray(array $values, bool $nulls = false): JsonType
    {
        return new JsonType(new Call(Func::JsonArray, SqlType::Json, $nulls ? null : 'absent', ...array_map(
            static fn (mixed $value): \EugeneErg\Preparer\Expression\Expression => ($value instanceof AbstractType ? $value : AbstractType::ofValue($value))->expression,
            $values,
        )));
    }

    /** A number of months as an interval (YEAR TO MONTH): Sql::months(3), Sql::months($t->n); a fraction fails. */
    public static function months(NumericType|int $months): \EugeneErg\Preparer\Type\MonthsType
    {
        return \EugeneErg\Preparer\Type\MonthsType::fromNumber($months);
    }

    /** A number of seconds, with a fraction, as a duration (DAY TO SECOND): Sql::seconds(90), Sql::seconds(0.5). */
    public static function seconds(NumericType|int|float $seconds): \EugeneErg\Preparer\Type\DurationType
    {
        return \EugeneErg\Preparer\Type\DurationType::fromNumber($seconds);
    }

    /** The current date and time of the database. */
    public static function now(): DateTimeType
    {
        return new DateTimeType(new Now());
    }

    /** CASE WHEN …: Sql::case()->when($cond, $then)->else($value). */
    /** A value bound as usual but printed as '***' in logs and errors: Sql::secret($token). */
    public static function secret(Secret|string $value): StringType
    {
        return new StringType(new Literal($value instanceof Secret ? $value : Secret::of($value), SqlType::String));
    }

    /** The time on the clocks of the session, LOCALTIMESTAMP: with no zone, where now() is a moment. */
    public static function localTimestamp(): DateTimeType
    {
        return new DateTimeType(new MomentCall(Func::LocalTimestamp, false, null));
    }

    /** The day of these numbers, at 00:00; a day the month lacks fails. */
    public static function makeDate(NumericType|int $year, NumericType|int $month, NumericType|int $day): DateTimeType
    {
        return self::made(Func::MakeDate, $year, $month, $day);
    }

    /** The time of these numbers, on no particular clocks; seconds may have a part: 1.5. */
    public static function makeTimestamp(NumericType|int $year, NumericType|int $month, NumericType|int $day, NumericType|int $hour, NumericType|int $minute, NumericType|int|float $second): DateTimeType
    {
        return self::made(Func::MakeTimestamp, $year, $month, $day, $hour, $minute, $second);
    }

    private static function made(Func $fn, NumericType|int|float ...$numbers): DateTimeType
    {
        return new DateTimeType(new MomentCall($fn, false, null, ...array_map(static fn (NumericType|int|float $n): Expression => $n instanceof NumericType ? $n->expression : new Literal($n), array_values($numbers))));
    }

    /** π, a double. */
    public static function pi(): NumericType
    {
        return new NumericType(new Call(Func::Pi, SqlType::Float, null));
    }

    /** The character of a code in Unicode: 1046 is 'Ж'. What is no code fails. */
    public static function chr(NumericType|int $code): StringType
    {
        if (is_int($code) && ($code < 1 || $code > 0x10FFFF || $code >= 0xD800 && $code <= 0xDFFF)) {
            throw new \InvalidArgumentException(sprintf('No character has the code %d.', $code));
        }

        return new StringType(new Call(Func::Chr, SqlType::String, null, $code instanceof NumericType ? $code->expression : new Literal($code)));
    }

    /** CONCAT_WS: the parts in one string, $separator between them; NULLs are left out, where ->concat() is NULL for one of them. */
    public static function concatWs(StringType|string $separator, StringType|string ...$parts): StringType
    {
        if ($parts === []) {
            throw new \InvalidArgumentException('CONCAT_WS() joins at least one value.');
        }

        $of = static fn (StringType|string $s): Expression => $s instanceof StringType ? $s->expression : new Literal($s);

        return new StringType(new Call(Func::ConcatWs, SqlType::String, null, $of($separator), ...array_map($of, array_values($parts))));
    }

    /**
     * The greatest of the values, NULLs skipped (NULL only when all are), in both databases.
     *
     * @template T of AbstractType
     * @param T $first
     * @return T
     */
    public static function greatest(AbstractType $first, AbstractType ...$others): AbstractType
    {
        return new ($first::class)(new Call(Func::Greatest, Widest::of($first->expression, ...array_map(static fn (AbstractType $v): Expression => $v->expression, array_values($others))), null, $first->expression, ...array_map(static fn (AbstractType $v) => $v->expression, array_values($others))));
    }

    /**
     * The least of the values, NULLs skipped.
     *
     * @template T of AbstractType
     * @param T $first
     * @return T
     */
    public static function least(AbstractType $first, AbstractType ...$others): AbstractType
    {
        return new ($first::class)(new Call(Func::Least, Widest::of($first->expression, ...array_map(static fn (AbstractType $v): Expression => $v->expression, array_values($others))), null, $first->expression, ...array_map(static fn (AbstractType $v) => $v->expression, array_values($others))));
    }

    /** Today's date (00:00:00). */
    public static function currentDate(): DateTimeType
    {
        return new DateTimeType(new Call(Func::CurrentDate, SqlType::DateTime, null));
    }

    /** Whose rights count here: CURRENT_USER. 'anna' in PostgreSQL, 'anna@localhost' in MySQL (docs/functions.md, Any type). */
    public static function currentUser(): StringType
    {
        return new StringType(new Call(Func::CurrentUser, SqlType::String, null));
    }

    /** What the clock of the session shows now: CURRENT_TIME, without an offset. */
    public static function currentTime(): TimeType
    {
        return new TimeType(new Call(Func::CurrentTime, SqlType::Time, null));
    }

    /**
     * Full-text search in several texts read as one document (docs/search.md): words may be in any of them,
     * a phrase stays inside one; NULL ones have no words. Its index: CreateIndex with the same columns.
     *
     * @param non-empty-list<StringType> $texts
     */
    public static function search(array $texts, string $search, string $language = 'simple'): BooleanType
    {
        return new BooleanType(new \EugeneErg\Preparer\Expression\Function\TextMatch(\EugeneErg\Preparer\Expression\TextSearch::parse($search, $language), ...self::texts($texts)));
    }

    /**
     * occurrences() of several texts: the sum of them (docs/search.md).
     *
     * @param non-empty-list<StringType> $texts
     */
    public static function occurrences(array $texts, string $search): NumericType
    {
        return new NumericType(new \EugeneErg\Preparer\Expression\Function\TextScore(\EugeneErg\Preparer\Expression\TextSearch::parse($search), 'occurrences', ...self::texts($texts)));
    }

    /**
     * searchRank() of several texts read as one document: PostgreSQL's ts_rank (docs/search.md).
     *
     * @param non-empty-list<StringType> $texts
     */
    public static function searchRank(array $texts, string $search, string $language = 'simple'): NumericType
    {
        return new NumericType(new \EugeneErg\Preparer\Expression\Function\TextScore(\EugeneErg\Preparer\Expression\TextSearch::parse($search, $language), 'rank', ...self::texts($texts)));
    }

    /**
     * @param non-empty-list<StringType> $texts
     * @return non-empty-list<\EugeneErg\Preparer\Expression\Expression>
     */
    private static function texts(array $texts): array
    {
        return array_map(static fn (StringType $t): \EugeneErg\Preparer\Expression\Expression => $t->expression, $texts);
    }

    /**
     * (start, end) OVERLAPS (start, end) of the standard: the two periods share a moment. The end is not of a period,
     * unless it is its start too; ends in the wrong order are turned about.
     */
    public static function overlaps(DateTimeType $start, DateTimeType $end, DateTimeType $otherStart, DateTimeType $otherEnd): BooleanType
    {
        return new BooleanType(new Call(Func::Overlaps, SqlType::Boolean, null, $start->expression, $end->expression, $otherStart->expression, $otherEnd->expression));
    }

    /** A random number from 0 to 1, new for each row: random() / RAND(). */
    public static function random(): NumericType
    {
        return new NumericType(new Random());
    }

    /**
     * A string of PHP that is bytes, not a text: X'00ff'. Next to a column described as Column::bytes() any string is,
     * here it is said for the rest (docs/bytes.md).
     */
    public static function bytes(string|\EugeneErg\Preparer\Secret $bytes): StringType
    {
        return new StringType(new Literal($bytes, SqlType::String, bytes: true));
    }

    /** A new uuid of random numbers for each row (version 4): GEN_RANDOM_UUID(). */
    public static function randomUuid(): StringType
    {
        return new StringType(new NewUuid(false));
    }

    /** A new uuid that begins with the time (version 7), so that later ones are greater: for keys. UUIDV7(). */
    public static function uuidV7(): StringType
    {
        return new StringType(new NewUuid(true));
    }

    public static function case(): CaseBuilder
    {
        return new CaseBuilder();
    }

    /** A named value given later: CompiledQuery::bind([$name => …]). */
    /**
     * A named value given at bind(): typed like a column of a table that is not described —
     * Sql::param('min', SqlType::Integer) compares with numbers, and bind() refuses a value of another kind.
     *
     * @return ($type is SqlType::Integer|SqlType::Numeric|SqlType::Float ? NumericType : ($type is SqlType::String ? StringType
     *     : ($type is SqlType::Boolean ? BooleanType : ($type is SqlType::DateTime ? DateTimeType : ($type is SqlType::Time ? TimeType : ($type is SqlType::Json ? JsonType : ($type is SqlType::Months ? \EugeneErg\Preparer\Type\MonthsType
     *     : ($type is SqlType::Duration ? \EugeneErg\Preparer\Type\DurationType
     *     : ($type is SqlType::Interval ? \EugeneErg\Preparer\Type\IntervalType : ($type is SqlType::Inet ? \EugeneErg\Preparer\Type\InetType : MixedType))))))))))
     */
    public static function param(string $name, SqlType $type = SqlType::Unknown): AbstractType
    {
        $param = new Param($name, $type);

        return match ($type) {
            SqlType::Integer, SqlType::Numeric, SqlType::Float => new NumericType($param),
            SqlType::String => new StringType($param),
            SqlType::Boolean => new BooleanType($param),
            SqlType::DateTime => new DateTimeType($param),
            SqlType::Time => new TimeType($param),
            SqlType::Json => new JsonType($param),
            SqlType::Set => throw new \InvalidArgumentException('A set is not a parameter: its values are a list, of a column (docs/set.md).'),
            SqlType::TextVector => throw new \InvalidArgumentException('A text vector is not a parameter: the database makes it from text (docs/search.md).'),
            SqlType::Geometry, SqlType::Point, SqlType::SolidPolygon, SqlType::Path, SqlType::Segment, SqlType::Box, SqlType::Circle, SqlType::Line => throw new \InvalidArgumentException('A figure is no parameter: a Geometry value, GeometryType::value() (docs/geometry.md).'),
            // an address is given as text and checked by the database (docs/inet.md)
            SqlType::Inet => new \EugeneErg\Preparer\Type\InetType(new Call(Func::Cast, SqlType::Inet, SqlType::Inet->value, $param)),
            SqlType::Months => new \EugeneErg\Preparer\Type\MonthsType($param),
            SqlType::Duration => new \EugeneErg\Preparer\Type\DurationType($param),
            SqlType::Interval => new \EugeneErg\Preparer\Type\IntervalType($param),
            SqlType::Array => throw new \InvalidArgumentException('An array is not a parameter: pass a PHP list as a value (docs/arrays.md).'),
            SqlType::Range, SqlType::MultiRange => throw new \InvalidArgumentException('A range is not a parameter: pass a Range or a MultiRange as a value (docs/ranges.md).'),
            SqlType::Unknown => new MixedType($param),
        };
    }

    /** @param array<string, int|float|string|bool|\DateTimeInterface|\BackedEnum|null|Secret|list<mixed>> $bindings values; a Secret is printed as *** */
    public static function statement(#[Language('SQL')] string $sql, array $bindings = []): Statement
    {
        return (new Builder($sql, $bindings))->statement(self::parse($sql, SqlGrammar::statement()));
    }

    /** @param array<string, int|float|string|bool|\DateTimeInterface|\BackedEnum|null|Secret|list<mixed>> $bindings values; a Secret is printed as *** */
    public static function select(#[Language('SQL')] string $sql, array $bindings = []): SelectQuery
    {
        return self::expect(self::statement($sql, $bindings), SelectQuery::class);
    }

    /**
     * Rows for other queries to read, a source as a table is: Sql::rows("FROM {$orders} o WHERE o.total > 100"). What is
     * taken of them is said there, or by new SelectQuery([…], $rows).
     *
     * @param array<string, int|float|string|bool|\DateTimeInterface|\BackedEnum|null|Secret|list<mixed>> $bindings values; a Secret is printed as ***
     */
    public static function rows(#[Language('SQL')] string $sql, array $bindings = []): Rows
    {
        return (new Builder($sql, $bindings))->source(self::parse($sql, SqlGrammar::statement()));
    }

    /** @param array<string, int|float|string|bool|\DateTimeInterface|\BackedEnum|null|Secret|list<mixed>> $bindings values; a Secret is printed as *** */
    public static function insert(#[Language('SQL')] string $sql, array $bindings = []): InsertQuery
    {
        return self::expect(self::statement($sql, $bindings), InsertQuery::class);
    }

    /** @param array<string, int|float|string|bool|\DateTimeInterface|\BackedEnum|null|Secret|list<mixed>> $bindings values; a Secret is printed as *** */
    public static function update(#[Language('SQL')] string $sql, array $bindings = []): UpdateQuery
    {
        return self::expect(self::statement($sql, $bindings), UpdateQuery::class);
    }

    /** @param array<string, int|float|string|bool|\DateTimeInterface|\BackedEnum|null|Secret|list<mixed>> $bindings values; a Secret is printed as *** */
    public static function delete(#[Language('SQL')] string $sql, array $bindings = []): DeleteQuery
    {
        return self::expect(self::statement($sql, $bindings), DeleteQuery::class);
    }

    /**
     * A fragment for the object API: $query->where(Sql::condition("{$t}.a > 1 OR {$t}.b IS NULL")).
     *
     * @param array<string, int|float|string|bool|\DateTimeInterface|\BackedEnum|null|Secret|list<mixed>> $bindings
     */
    public static function condition(#[Language('SQL')] string $sql, array $bindings = []): BooleanType
    {
        return new BooleanType(self::expr($sql, $bindings)->expression);
    }

    /** @param array<string, int|float|string|bool|\DateTimeInterface|\BackedEnum|null|Secret|list<mixed>> $bindings values; a Secret is printed as *** */
    public static function expr(#[Language('SQL')] string $sql, array $bindings = []): AbstractType
    {
        return (new Builder($sql, $bindings))->fragment(self::parse($sql, SqlGrammar::expression()));
    }

    /**
     * An expression over the columns of $table, written bare: how a dialect reads a CHECK or DEFAULT back.
     *
     * @internal
     */
    public static function exprOver(string $sql, \EugeneErg\Preparer\Source\Table $table): AbstractType
    {
        return (new Builder($sql, [], native: true))->fragment(self::parse($sql, SqlGrammar::expression()), $table);
    }

    /**
     * A query as the database wrote it back (a view's definition): not a string of the program, so it holds
     * no program values — the reason Sql::select() wants its SQL in place does not apply.
     *
     * @internal
     */
    public static function readBack(string $sql): SelectQuery
    {
        return self::expect((new Builder($sql, [], native: true))->statement(self::parse($sql, SqlGrammar::statement())), SelectQuery::class);
    }

    /**
     * How values of a type named in SQL behave, in either database's spelling.
     *
     * @internal
     */
    public static function typeOf(string $name): SqlType
    {
        return CastBuilder::typeOfName($name);
    }

    private static function parse(string $sql, \EugeneErg\PegParser\Grammar $grammar): \EugeneErg\PegParser\Nodes\Node
    {
        $sql = Comments::blank($sql);

        try {
            return (new Parser($grammar))->parse($sql);
        } catch (ParseException $e) {
            throw SyntaxException::at($sql, $e->offset, (string) preg_replace('/ at line \d+, column \d+/', '', $e->getMessage()), $e);
        }
    }

    /**
     * Whether a string can be read, whatever its objects are: for PHPStan, which does not always know them.
     *
     * @internal
     */
    public static function check(string $method, string $sql): void
    {
        $root = self::parse($sql, in_array($method, ['condition', 'expr'], true) ? SqlGrammar::expression() : SqlGrammar::statement());
        (new Tree(Comments::blank($sql), []))->refuseUnknownCalls($root);
    }

    /**
     * @template T of Statement
     * @param class-string<T> $class
     * @return T
     */
    private static function expect(Statement $statement, string $class): Statement
    {
        if (!$statement instanceof $class) {
            throw new SyntaxException(sprintf('Expected %s, got %s.', $class, $statement::class), 1, 1);
        }

        return $statement;
    }
}
