<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Expression\DateFormat;

/**
 * A date read from a text by a format (docs/functions.md, Dates as text). TO_DATE() of PostgreSQL reads '25/12-2026xx' by
 * DD.MM.YYYY, STR_TO_DATE() of MySQL gives NULL for it: here the text is checked by a pattern made of the format, then its
 * parts are put in the order every database reads.
 *
 * @internal
 */
final readonly class DateReading
{
    private const PATTERNS = [
        'YYYY' => '(?!0000)[0-9]{4}', 'YY' => '[0-9]{2}', 'MM' => '0[1-9]|1[0-2]', 'DD' => '0[1-9]|[12][0-9]|3[01]', 'HH24' => '[01][0-9]|2[0-3]', 'HH12' => '0[1-9]|1[0-2]',
        'MI' => '[0-5][0-9]', 'SS' => '[0-5][0-9]', 'FF3' => '[0-9]{3}', 'FF6' => '[0-9]{6}', 'AM' => '[AaPp][Mm]',
        'FMMM' => '0?[1-9]|1[0-2]', 'FMDD' => '0?[1-9]|[12][0-9]|3[01]', 'FMHH24' => '[01]?[0-9]|2[0-3]', 'FMHH12' => '0?[1-9]|1[0-2]',
    ];

    /** @param array<string, int> $places the parts by the numbers of their groups */
    private function __construct(public string $pattern, private array $places, private string $group)
    {
    }

    /** @param string $group what stands before the number of a group in a replacement */
    public static function by(string $option, string $end, string $group): self
    {
        $pattern = '';
        $places = [];

        foreach (DateFormat::parts($option) as $part) {
            if ($part[0] === null) {
                $pattern .= preg_replace('/[^\p{L}\p{N}\s]/u', '\\\\$0', $part[1]);
            } else {
                $pattern .= '(' . self::PATTERNS[$part[0]] . ')';
                $places[str_replace('FM', '', $part[0])] = count($places) + 1;
            }
        }

        return new self('^' . $pattern . $end, $places, $group);
    }

    /** The replacement that writes it as 2026-12-25 10:20:30.5; the century apart where the year has two digits, the hour up to 12 too. */
    public function text(): string
    {
        $of = fn (string $none, string ...$names): string => array_reduce($names, fn (?string $found, string $name): ?string => $found ?? $this->group($name), null) ?? $none;

        return $of('', 'YYYY', 'YY') . '-' . $of('01', 'MM') . '-' . $of('01', 'DD') . ' ' . $of('00', 'HH24') . ':' . $of('00', 'MI') . ':' . $of('00', 'SS') . '.' . $of('0', 'FF3', 'FF6');
    }

    public function group(string $part): ?string
    {
        return isset($this->places[$part]) ? $this->group . $this->places[$part] : null;
    }
}
