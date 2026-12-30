<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use Closure;
use EugeneErg\Preparer\Expression\Param;
use LogicException;

/**
 * The text of a query before its placeholders are put in: one waits for a list, IN (:ids), and how many it takes is known
 * when the list is given.
 *
 * @internal
 */
final readonly class Template
{
    /** The n-th value: \x00n\x00. */
    private const VALUE = '/\x00(\d+)\x00/';

    /** x IN (:ids) as a whole, and in it what is written for one of the list. */
    private const LISTED = '/\x01([^\x01\x02]*)\x02([^\x01\x02]*)\x02([^\x01\x02]*)\x01/';

    /**
     * @param list<int|float|string|bool|Param|null> $params
     * @param array<int, true> $secrets
     * @param Closure(int): string $placeholder
     * @param string $false how the database writes it
     */
    public function __construct(private string $text, private array $params, private array $secrets, private Closure $placeholder, private string $false)
    {
    }

    public static function listed(string $before, string $one, string $after): string
    {
        return "\x01$before\x02$one\x02$after\x01";
    }

    public function hasLists(): bool
    {
        return str_contains($this->text, "\x01");
    }

    /** Its text after these words. */
    public function after(string $words): self
    {
        return new self($words . $this->text, $this->params, $this->secrets, $this->placeholder, $this->false);
    }

    /** @return array{string, list<int|float|string|bool|Param|null>, list<int>} the text, its values in their order, which of them are secret */
    public function written(): array
    {
        $params = $secret = [];
        // placeholders are numbered in text order, whatever order they were created in
        $sql = (string) preg_replace_callback(self::VALUE, function (array $m) use (&$params, &$secret): string {
            if (isset($this->secrets[(int) $m[1]])) {
                $secret[] = count($params);
            }

            $params[] = $this->params[(int) $m[1]];

            return ($this->placeholder)(count($params));
        }, str_replace(["\x01", "\x02"], '', $this->text));

        return [$sql, $params, $secret];
    }

    /**
     * Each list written out, one placeholder for one of its values; of none, IN is false. A list not given is left to wait.
     *
     * @param array<string, mixed> $values by the names of the parameters
     * @param Closure(Param, mixed): (int|float|string|bool|null) $checked
     */
    public function of(array $values, Closure $checked): self
    {
        $params = $this->params;
        $write = function (array $m) use (&$params, $values, $checked): string {
            $value = preg_match(self::VALUE, $m[2], $of) === 1 ? $of[0] : throw new LogicException('A list of no parameter.');
            $param = $this->params[(int) trim($value, "\x00")] ?? null;

            if (!$param instanceof Param || !array_key_exists($param->name, $values)) {
                return $m[0];
            }

            $list = is_array($values[$param->name]) ? $values[$param->name] : [$values[$param->name]];
            $one = [];

            foreach ($list as $item) {
                if ($item === null) {
                    throw new LogicException(sprintf('The list :%s has NULL in it: nothing is equal to it, and NOT IN would find nothing. Leave it out, and ask for NULL by isNull().', $param->name));
                }

                $params[] = $checked($param, $item);
                $one[] = str_replace($value, "\x00" . array_key_last($params) . "\x00", $m[2]);
            }

            return $one === [] ? $this->false : $m[1] . implode(', ', $one) . $m[3];
        };
        $text = $this->text;

        do {
            // what is looked for in a list may have a list in it: the inner one first
            $before = $text;
            $text = (string) preg_replace_callback(self::LISTED, $write, $before);
        } while ($text !== $before);

        return new self($text, $params, $this->secrets, $this->placeholder, $this->false);
    }
}
