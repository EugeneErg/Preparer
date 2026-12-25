<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\Language;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Bytes;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Concat;
use EugeneErg\Preparer\Expression\Function\Length;
use EugeneErg\Preparer\Expression\Function\Like;
use EugeneErg\Preparer\Expression\Function\Lower;
use EugeneErg\Preparer\Expression\Function\Upper;
use EugeneErg\Preparer\Expression\Literal;

final readonly class StringType extends AbstractType
{
    /** % any run, _ one character; $escape before one of them makes it itself, a backslash unless said otherwise. */
    public function like(self|string $pattern, ?string $escape = null): BooleanType
    {
        if ($escape !== null && mb_strlen($escape, 'UTF-8') !== 1) {
            throw new \InvalidArgumentException('ESCAPE is one character.');
        }

        return new BooleanType(new Like($this->expression, $this->operand($pattern), ...($escape === null ? [] : [$this->operand($escape)])));
    }

    public function lower(): self
    {
        return new self(new Lower($this->expression));
    }

    public function upper(): self
    {
        return new self(new Upper($this->expression));
    }

    /** In characters. */
    public function length(): NumericType
    {
        return new NumericType(new Length($this->expression));
    }

    /** NULL if any part is NULL. */
    public function concat(self|string ...$parts): self
    {
        return new self(new Concat(
            $this->expression,
            ...array_map(fn (self|string $p) => $p instanceof self ? $p->expression : new Literal($p), array_values($parts)),
        ));
    }

    /**
     * Full-text search, as a search box reads it (docs/search.md): words all needed, "a phrase", -word not
     * there, `or` between alternatives; case does not count, accents do. NULL text has no words: false.
     * MySQL searches only a column with a FULLTEXT index (CreateIndex fulltext: true).
     * $language: a PostgreSQL text search configuration ('russian', 'english'…) — word forms and stop words
     * of that language; PostgreSQL only (E15 in MySQL), its index made with the same (fulltext: 'russian').
     */
    public function search(string $search, string $language = 'simple'): BooleanType
    {
        return new BooleanType(new \EugeneErg\Preparer\Expression\Function\TextMatch(\EugeneErg\Preparer\Expression\TextSearch::parse($search, $language), $this->expression));
    }

    /**
     * How many times the words and phrases the search needs are in the text (docs/search.md): whole words,
     * case aside, each phrase as a whole; -words do not count; 0 for NULL text. The same in both databases
     * and for each row alone — to order what search() found.
     */
    public function occurrences(string $search): NumericType
    {
        return new NumericType(new \EugeneErg\Preparer\Expression\Function\TextScore(\EugeneErg\Preparer\Expression\TextSearch::parse($search), 'occurrences', $this->expression));
    }

    /**
     * PostgreSQL's ts_rank of the text for the search (docs/search.md): the words, how often, how near; in
     * a language too. 0 for NULL text. MySQL weighs a row by the rest of the table: E15 there.
     */
    public function searchRank(string $search, string $language = 'simple'): NumericType
    {
        return new NumericType(new \EugeneErg\Preparer\Expression\Function\TextScore(\EugeneErg\Preparer\Expression\TextSearch::parse($search, $language), 'rank', $this->expression));
    }

    /**
     * This string compared by the rules of a language: Ä stands beside A in German and after Z in Swedish. In what it is compared
     * or sorted, orderBy(), less(), equals(), like(), groupBy(), max(). A string is the name of the rules in your database.
     */
    public function collate(Language|string $rules): self
    {
        if ($rules === '') {
            throw new \InvalidArgumentException('Rules of comparing have a name: collate(Language::Swedish), collate(\'my_rules\').');
        }

        return new self(new Call(Func::Collate, SqlType::String, $rules instanceof Language ? 'language:' . $rules->value : 'name:' . $rules, $this->expression));
    }

    /** LIKE without regard to case, in both databases (MySQL's LIKE otherwise follows the collation). */
    public function ilike(self|string $pattern): BooleanType
    {
        return new BooleanType(new Call(Func::Ilike, SqlType::Boolean, null, $this->expression, $this->operand($pattern)));
    }

    /**
     * Matches the regular expression somewhere in the text. The common part of both engines is safe:
     * classes [a-z], \d \w \s, anchors, groups, alternation, quantifiers. PostgreSQL has its own engine,
     * MySQL 8 ICU: look-behind, possessive quantifiers and Unicode properties differ.
     */
    public function matches(self|string $pattern, bool $ignoreCase = false): BooleanType
    {
        return new BooleanType(new Call(Func::RegexMatch, SqlType::Boolean, $ignoreCase ? 'i' : 'c', $this->expression, $this->operand($pattern)));
    }

    /**
     * Every match replaced (PostgreSQL alone would replace the first). In $replacement $1 is a group,
     * $0 the whole match, \$ a dollar and \\ a backslash, in both databases.
     */
    public function replaceMatches(self|string $pattern, string $replacement, bool $ignoreCase = false): self
    {
        return new self(new Call(Func::RegexReplace, SqlType::String, ($ignoreCase ? 'i' : 'c') . $replacement, $this->expression, $this->operand($pattern)));
    }

    /** The first match, whole (not its first group, as PostgreSQL's SUBSTRING … FROM would give); NULL when none. */
    public function firstMatch(self|string $pattern, bool $ignoreCase = false): self
    {
        return new self(new Call(Func::RegexSubstr, SqlType::String, $ignoreCase ? 'i' : 'c', $this->expression, $this->operand($pattern)));
    }

    /** From the $from-th character (1-based), $length of them or to the end. */
    public function substring(NumericType|int $from, NumericType|int|null $length = null): self
    {
        $arguments = [$this->expression, $this->number($from)];

        if ($length !== null) {
            $arguments[] = $this->number($length);
        }

        return new self(new Call(Func::Substring, SqlType::String, null, ...$arguments));
    }

    /** Without spaces at both ends. */
    public function trim(): self
    {
        return new self(new Call(Func::Trim, SqlType::String, null, $this->expression));
    }

    public function trimLeft(): self
    {
        return new self(new Call(Func::Ltrim, SqlType::String, null, $this->expression));
    }

    public function trimRight(): self
    {
        return new self(new Call(Func::Rtrim, SqlType::String, null, $this->expression));
    }

    /** Every occurrence of $search replaced. */
    public function replace(self|string $search, self|string $replacement): self
    {
        return new self(new Call(Func::Replace, SqlType::String, null, $this->expression, $this->operand($search), $this->operand($replacement)));
    }

    /** Where $needle starts (1-based), 0 when it is not there. */
    public function position(self|string $needle): NumericType
    {
        return new NumericType(new Call(Func::Position, SqlType::Integer, null, $this->operand($needle), $this->expression));
    }

    public function left(NumericType|int $length): self
    {
        return new self(new Call(Func::Left, SqlType::String, null, $this->expression, $this->number($length)));
    }

    public function right(NumericType|int $length): self
    {
        return new self(new Call(Func::Right, SqlType::String, null, $this->expression, $this->number($length)));
    }

    /** Filled on the left to $length characters (cut to it when longer). */
    public function padLeft(NumericType|int $length, string $fill = ' '): self
    {
        return new self(new Call(Func::Lpad, SqlType::String, null, $this->expression, $this->number($length), new Literal($fill)));
    }

    public function padRight(NumericType|int $length, string $fill = ' '): self
    {
        return new self(new Call(Func::Rpad, SqlType::String, null, $this->expression, $this->number($length), new Literal($fill)));
    }

    public function reverse(): self
    {
        return new self(new Call(Func::Reverse, SqlType::String, null, $this->expression));
    }

    /** $times over; none or less — an empty string. */
    public function repeat(NumericType|int $times): self
    {
        return new self(new Call(Func::Repeat, SqlType::String, null, $this->expression, $this->number($times)));
    }

    /**
     * What stands between the separators, by its number: 1 is the first, -1 the last; none such — an empty string.
     * 'ann@mail.com' ->splitPart('@', 2) is 'mail.com'.
     */
    public function splitPart(self|string $separator, NumericType|int $part): self
    {
        if ($part === 0) {
            throw new \InvalidArgumentException('The parts are counted from 1, and from -1 at the end: there is no part 0.');
        }

        $by = $this->operand($separator);
        $number = $this->number($part);
        $known = $by instanceof Literal && $by->value !== null && $by->value !== '';

        return new self(new Call(Func::SplitPart, SqlType::String, ($number instanceof Literal ? $number->value : '') . '|' . ($known ? 'known' : ''), $this->expression, $by, $number));
    }

    /**
     * Cut by the separator into an array of strings: 'a,b' ->split(',') is ['a', 'b']; an empty string has no elements.
     *
     * @return ArrayType<self>
     */
    public function split(self|string $separator): ArrayType
    {
        /** @var ArrayType<self> of its own column type */
        return new ArrayType(new \EugeneErg\Preparer\Expression\Function\ArrayCall(
            Func::SplitToArray,
            new \EugeneErg\Preparer\Expression\ArrayOf(\EugeneErg\Preparer\Schema\ColumnType::text()),
            null,
            $this->expression,
            $this->operand($separator),
        ));
    }

    /** $with written over $length characters (as many as it has) from the $from-th: '79161234567' ->overlay('***', 5) is '7916***4567'. */
    public function overlay(self|string $with, NumericType|int $from, NumericType|int|null $length = null): self
    {
        if (is_int($from) && $from < 1) {
            throw new \InvalidArgumentException(sprintf('Characters are counted from 1: there is no %d.', $from));
        }

        return new self(new Call(Func::Overlay, SqlType::String, is_int($from) ? 'known' : null, $this->expression, $this->operand($with), $this->number($from), ...($length === null ? [] : [$this->number($length)])));
    }

    /**
     * Each character of $from becomes the one at its place in $to, all at once; those with no place there are left out:
     * '+7 (916)' ->translate('+ ()', '') is '7916'.
     */
    public function translate(self|string $from, self|string $to): self
    {
        [$a, $b] = [$this->operand($from), $this->operand($to)];
        $known = $a instanceof Literal && $b instanceof Literal && is_string($a->value) && is_string($b->value) && mb_check_encoding([$a->value, $b->value], 'UTF-8');

        return new self(new Call(Func::Translate, SqlType::String, $known ? json_encode([$a->value, $b->value], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null, $this->expression, $a, $b));
    }

    /** Each word with a capital letter, its other letters small. */
    public function initcap(): self
    {
        return new self(new Call(Func::Initcap, SqlType::String, null, $this->expression));
    }

    /** The bytes, or the text in UTF-8, written in hex or base64. */
    public function encode(\EugeneErg\Preparer\Enum\Encoding $as): self
    {
        return new self(new Call(Func::Encode, SqlType::String, $as->value . (Bytes::of($this->expression) ? '|b' : '|'), $this->expression));
    }

    /** The bytes written so in this text; another text fails. */
    public function decode(\EugeneErg\Preparer\Enum\Encoding $from): self
    {
        return new self(new Call(Func::Decode, SqlType::String, $from->value, $this->expression));
    }

    /** The code of its first character in Unicode: 'Жук' is 1046; of an empty text 0. Sql::chr() the other way. */
    public function ascii(): NumericType
    {
        return new NumericType(new Call(Func::Ascii, SqlType::Integer, null, $this->expression));
    }

    /** How many bytes it takes: of a text in UTF-8, whatever the column keeps. */
    public function octetLength(): NumericType
    {
        return new NumericType(new Call(Func::OctetLength, SqlType::Integer, Bytes::of($this->expression) ? '|b' : '|', $this->expression));
    }

    /** MD5, 32 hex digits, of the text in UTF-8 or of the bytes: to tell values apart, not for passwords. */
    public function md5(): self
    {
        return $this->hash(Func::Md5);
    }

    /** SHA-1, 40 hex digits. MySQL's: PostgreSQL has it in an extension only (E15), sha2() is in both. */
    public function sha1(): self
    {
        return $this->hash(Func::Sha1);
    }

    /** SHA-2 of 224, 256, 384 or 512 bits, in hex digits. */
    public function sha2(int $bits = 256): self
    {
        if (!in_array($bits, [224, 256, 384, 512], true)) {
            throw new \InvalidArgumentException(sprintf('SHA-2 is of 224, 256, 384 or 512 bits, not of %d.', $bits));
        }

        return $this->hash(Func::Sha2, (string) $bits);
    }

    private function hash(Func $fn, string $bits = ''): self
    {
        return new self(new Call($fn, SqlType::String, $bits . (Bytes::of($this->expression) ? 'b' : ''), $this->expression));
    }

    /** The words PostgreSQL reads: true, yes, on, 1 / false, no, off, 0; another text fails. */
    public function toBoolean(): BooleanType
    {
        return new BooleanType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::boolean()));
    }

    public function toInteger(): NumericType
    {
        return new NumericType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::integer()));
    }

    public function toNumeric(): NumericType
    {
        return new NumericType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::numeric()));
    }

    /**
     * 'Y-m-d H:i:s[.u]' (or 'Y-m-d') as a date and time, or by the letters of ->format(): ->toDateTime('d.m.Y') of
     * '25.12.2026'. Another text fails.
     */
    public function toDateTime(?string $format = null): DateTimeType
    {
        if ($format !== null) {
            $by = \EugeneErg\Preparer\Expression\DateFormat::toRead(\EugeneErg\Preparer\Expression\DateFormat::ofPhp($format));

            return new DateTimeType(new \EugeneErg\Preparer\Expression\Function\MomentCall(Func::ParseDate, false, $by, $this->expression));
        }

        return new DateTimeType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::dateTime()));
    }

    /**
     * This text read as JSON, and the value at $path in it: ->json('user', 'age')->number().
     * Text that is not JSON fails in the database.
     */
    public function json(string|int ...$path): JsonType
    {
        return (new JsonType(new Call(Func::Cast, SqlType::Json, SqlType::Json->value, $this->expression)))->get(...$path);
    }

    /** IS JSON [VALUE | OBJECT | ARRAY | SCALAR]: whether the text is JSON (of that shape); NULL for NULL. */
    public function isJson(\EugeneErg\Preparer\Enum\JsonShape $shape = \EugeneErg\Preparer\Enum\JsonShape::Value): BooleanType
    {
        return new BooleanType(new Call(Func::IsJson, SqlType::Boolean, $shape->value, $this->expression));
    }

    private function number(NumericType|int $value): \EugeneErg\Preparer\Expression\Expression
    {
        return $value instanceof NumericType ? $value->expression : new Literal($value);
    }
}
