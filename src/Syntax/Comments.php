<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

/**
 * Comments of the standard, -- to the end of the line and /* … *\/ (one inside another too), are spaces for the
 * parser: as many as there were characters, so that an error names the place of the string as it was written.
 *
 * @internal
 */
final class Comments
{
    /** What is quoted is no comment, whatever is in it. A doubled quote is two texts side by side here. */
    private const PATTERN = <<<'REGEX'
        ~'[^']*+'|"[^"]*+"|`[^`]*+`|--[^\n]*+|(?<block>/\*(?:[^*/]++|\*(?!/)|/(?!\*)|(?&block))*+\*/)|/\*~
        REGEX;

    public static function blank(string $sql): string
    {
        $blank = preg_replace_callback(self::PATTERN, static function (array $match) use ($sql): string {
            /** @phpstan-ignore offsetAccess.nonArray (PREG_OFFSET_CAPTURE: each match with its place) */
            [$text, $offset] = $match[0];

            if (!str_starts_with($text, '--') && !str_starts_with($text, '/*')) {
                return $text;
            }

            $refuse = static fn (string $message): SyntaxException => SyntaxException::at($sql, mb_strlen(substr($sql, 0, (int) $offset)), $message);

            if ($text === '/*') {
                throw $refuse('The comment is not closed: */ is missing.');
            }

            // MySQL runs what is in /*! … */, and /*+ … */ is a hint: neither may be lost unseen
            if (preg_match('~^/\*[!+]~', $text) === 1) {
                throw $refuse('/*! … */ and /*+ … */ are commands to a database, not comments, and are not supported.');
            }

            return (string) preg_replace('/[^\n]/u', ' ', $text);
        }, $sql, -1, $count, PREG_OFFSET_CAPTURE);

        return $blank ?? throw new SyntaxException('The string is not read: ' . preg_last_error_msg() . '.', 1, 1);
    }
}
