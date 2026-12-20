<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

/**
 * The numbers of a JSON text that MySQL would not keep (docs/functions.md, JSON numbers): MySQL reads a number
 * with a fraction or an exponent as a double (1.50 is 1.5, 3.141592653589793238 is 3.141592653589793) and an
 * integer past 64 bits too; PostgreSQL keeps them as written. Each is found with its path, as PostgreSQL
 * would keep it: its digits and scale (1e3 is 1000, 1.50e1 is 15.0), to be put back as a DECIMAL.
 *
 * @internal
 */
final class JsonNumbers
{
    private int $at = 0;

    private function __construct(private readonly string $text)
    {
    }

    /**
     * The numbers to put back: MySQL path ⇒ [digits, precision, scale]; none for a text that is not JSON (the
     * database tells that).
     *
     * @return array<string, array{string, int, int}>
     */
    public static function inexact(string $text): array
    {
        $reader = new self($text);

        try {
            $value = $reader->value();
            $reader->space();

            if ($reader->at !== strlen($text)) {
                return [];
            }
        } catch (\UnexpectedValueException) {
            return [];
        }

        $found = [];
        self::walk($value, '$', $found);

        return $found;
    }

    /**
     * @param array{string, mixed} $value
     * @param array<string, array{string, int, int}> $found
     */
    private static function walk(array $value, string $path, array &$found): void
    {
        [$kind, $content] = $value;

        if ($kind === 'number') {
            $exact = self::exact((string) $content);

            if ($exact !== null) {
                $found[$path] = $exact;
            }

            return;
        }

        if (!is_array($content)) {
            return;
        }

        foreach ($content as $key => $item) {
            /** @var array{string, mixed} $item */
            self::walk($item, $kind === 'object'
                ? $path . '.' . json_encode((string) $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : $path . '[' . $key . ']', $found);
        }
    }

    /**
     * A number as PostgreSQL keeps it — digits, precision, scale — when MySQL would not keep it; null when it
     * would (an integer of 64 bits).
     *
     * @return array{string, int, int}|null
     */
    private static function exact(string $number): ?array
    {
        preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/', $number, $m);
        [$sign, $whole, $fraction, $exponent] = [$m[1] ?? '', $m[2] ?? '0', $m[3] ?? '', (int) ($m[4] ?? 0)];

        if ($fraction === '' && !isset($m[4])) {
            $magnitude = ltrim($whole, '0');
            $fits = strlen($magnitude) < 19 || (strlen($magnitude) === 19 && strcmp($magnitude, $sign === '-' ? '9223372036854775808' : '9999999999999999999') <= 0)
                || ($sign === '' && strlen($magnitude) === 20 && strcmp($magnitude, '18446744073709551615') <= 0);

            if ($fits) {
                return null;
            }
        }

        // the point moved by the exponent: 1.50e1 is 15.0, 15e-3 is 0.015
        $digits = $whole . $fraction;
        $point = strlen($whole) + $exponent;
        $scale = max(0, strlen($fraction) - $exponent);

        if ($point <= 0) {
            $digits = str_repeat('0', 1 - $point) . $digits;
            $point = 1;
        } elseif ($point > strlen($digits)) {
            $digits .= str_repeat('0', $point - strlen($digits));
        }

        $integer = ltrim(substr($digits, 0, $point), '0');
        $decimals = substr($digits, $point, $scale);
        $decimals .= str_repeat('0', $scale - strlen($decimals));
        $precision = max(1, strlen($integer) + $scale);

        if ($precision > 65 || $scale > 30) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                'A JSON number of %d digits, %d after the point: MySQL keeps 65 and 30 (DECIMAL), a double rounds it (docs/functions.md).',
                $precision,
                $scale,
            ));
        }

        return [$sign . ($integer === '' ? '0' : $integer) . ($scale > 0 ? '.' . $decimals : ''), $precision, $scale];
    }

    /** @return array{string, mixed} */
    private function value(): array
    {
        $this->space();
        $char = $this->text[$this->at] ?? '';

        /** @var array{string, mixed} */
        return match (true) {
            $char === '{' => $this->object(),
            $char === '[' => $this->list(),
            $char === '"' => ['string', $this->string()],
            preg_match('/\G-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/', $this->text, $m, 0, $this->at) === 1 => $this->take('number', $m[0]),
            preg_match('/\G(?:true|false|null)/', $this->text, $m, 0, $this->at) === 1 => $this->take('literal', $m[0]),
            default => throw new \UnexpectedValueException('Not JSON.'),
        };
    }

    /** @return array{string, string} */
    private function take(string $kind, string $lexeme): array
    {
        $this->at += strlen($lexeme);

        return [$kind, $lexeme];
    }

    /**
     * An object: its last value of a key is kept, as in MySQL and PostgreSQL.
     *
     * @return array{string, array<array-key, mixed>}
     */
    private function object(): array
    {
        $this->at++;
        $members = [];
        $this->space();

        if (($this->text[$this->at] ?? '') === '}') {
            $this->at++;

            return ['object', $members];
        }

        while (true) {
            $this->space();
            $key = $this->string();
            $this->expect(':');
            $members[$key] = $this->value();
            $this->space();
            $char = $this->text[$this->at++] ?? '';

            if ($char === '}') {
                return ['object', $members];
            }

            if ($char !== ',') {
                throw new \UnexpectedValueException('Not JSON.');
            }
        }
    }

    /** @return array{string, list<mixed>} */
    private function list(): array
    {
        $this->at++;
        $items = [];
        $this->space();

        if (($this->text[$this->at] ?? '') === ']') {
            $this->at++;

            return ['array', $items];
        }

        while (true) {
            $items[] = $this->value();
            $this->space();
            $char = $this->text[$this->at++] ?? '';

            if ($char === ']') {
                return ['array', $items];
            }

            if ($char !== ',') {
                throw new \UnexpectedValueException('Not JSON.');
            }
        }
    }

    private function string(): string
    {
        if (preg_match('/\G"(?:[^"\\\\]|\\\\.)*"/s', $this->text, $m, 0, $this->at) !== 1) {
            throw new \UnexpectedValueException('Not JSON.');
        }

        $this->at += strlen($m[0]);
        $value = json_decode($m[0]);

        return is_string($value) ? $value : throw new \UnexpectedValueException('Not JSON.');
    }

    private function expect(string $char): void
    {
        $this->space();

        if (($this->text[$this->at] ?? '') !== $char) {
            throw new \UnexpectedValueException('Not JSON.');
        }

        $this->at++;
    }

    private function space(): void
    {
        $this->at += strspn($this->text, " \t\n\r", $this->at);
    }
}
