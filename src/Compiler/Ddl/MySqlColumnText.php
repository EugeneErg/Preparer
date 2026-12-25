<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

/**
 * A column as SHOW CREATE TABLE writes it, to write it anew with one thing changed: MySQL has no SET NOT NULL and no
 * SET DATA TYPE, and MODIFY loses what it does not say — a comment, ON UPDATE, a collation (docs/ddl.md).
 *
 * @internal
 */
final readonly class MySqlColumnText
{
    private const NEXT = ['CHARACTER', 'COLLATE', 'GENERATED', 'NOT', 'NULL', 'DEFAULT', 'ON', 'AUTO_INCREMENT', 'COMMENT'];

    /**
     * @param list<string> $collation what belongs to the type: CHARACTER SET, COLLATE, SRID
     * @param list<string> $generated
     * @param list<string> $rest ON UPDATE, AUTO_INCREMENT, INVISIBLE, COMMENT…
     */
    private function __construct(
        private string $type,
        private array $collation,
        private array $generated,
        private bool $nullable,
        private ?string $default,
        private array $rest,
    ) {
    }

    public static function of(string $createTable, string $quotedName): ?self
    {
        if (preg_match('/^  ' . preg_quote($quotedName, '/') . ' (.+?),?$/m', $createTable, $line) !== 1) {
            return null;
        }

        preg_match_all('~/\*.*?\*/|(?:[^\s\'"`()]|(?<q>\'(?:[^\'\\\\]|\'\'|\\\\.)*\'|"(?:[^"\\\\]|""|\\\\.)*"|`(?:[^`]|``)*`)|(?<p>\((?:[^()\'"`]|(?&q)|(?&p))*\)))+~s', $line[1], $m);
        $words = $m[0];
        $take = static function (int $n) use (&$words): array {
            return array_splice($words, 0, $n);
        };
        $type = $take(1);

        while ($words !== [] && !in_array($words[0], self::NEXT, true) && !str_starts_with($words[0], '/*')) {
            $type[] = $words[0]; // unsigned, zerofill, precision
            $take(1);
        }

        [$collation, $generated, $nullable, $default, $rest] = [[], [], true, null, []];

        while ($words !== []) {
            match (true) {
                $words[0] === 'CHARACTER' => array_push($collation, ...$take(3)),
                $words[0] === 'COLLATE' => array_push($collation, ...$take(2)),
                str_contains($words[0], ' SRID ') => array_push($collation, ...$take(1)),
                $words[0] === 'GENERATED' => $generated = $take(5), // ALWAYS AS (…) STORED
                $words[0] === 'NOT' => $nullable = $take(2) === [], // NOT NULL
                $words[0] === 'NULL' => $take(1),
                $words[0] === 'DEFAULT' => $default = $take(2)[1] ?? null,
                default => array_push($rest, ...$take(1)),
            };
        }

        return new self(implode(' ', $type), $collation, $generated, $nullable, $default === 'NULL' ? null : $default, $rest);
    }

    /** TEXT, BLOB, JSON and figures take a default only in parentheses. */
    public function takesNoLiteral(): bool
    {
        return preg_match('/(text|blob|json|geometry|point|linestring|polygon|geometrycollection|geomcollection)$/i', $this->type) === 1;
    }

    /** (6) of DATETIME(6), as CURRENT_TIMESTAMP of its default has to have; $type: the new one. */
    public function fraction(?string $type): string
    {
        return preg_match('/^(?:datetime|timestamp|time)(\(\d\))/i', $type ?? $this->type, $m) === 1 && $m[1] !== '(0)' ? $m[1] : '';
    }

    /**
     * @param string|null $type a new one, with its collation
     * @param string|null $default "DEFAULT …"
     * @param string|null $comment a new one, quoted
     */
    public function write(string $quotedName, ?string $type, ?bool $nullable, ?string $default, bool $dropsDefault, ?string $comment = null): string
    {
        $rest = $this->rest;

        if ($comment !== null) {
            $at = array_search('COMMENT', $rest, true);
            array_splice($rest, $at === false ? count($rest) : (int) $at, $at === false ? 0 : 2, ['COMMENT', $comment]);
        }

        $kept = $this->default === null || $dropsDefault ? null : 'DEFAULT ' . $this->default;

        return implode(' ', array_filter([
            $quotedName,
            $type ?? implode(' ', [$this->type, ...$this->collation]),
            ...$this->generated,
            $nullable ?? $this->nullable ? 'NULL' : 'NOT NULL',
            $default ?? $kept,
            ...$rest,
        ], static fn (?string $s): bool => $s !== null));
    }
}
