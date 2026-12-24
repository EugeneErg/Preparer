<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use LogicException;
use WeakMap;
use WeakReference;

/**
 * Objects put into a string by interpolation: "{$users}" calls __toString(), which returns a token
 * "⟦t:9f3a61c2:17⟧"; the parser takes the object back by it. The word in the middle is new in every process: no text of a
 * user is a token by chance or by intent.
 *
 * Objects are held weakly, so the registry does not grow forever (the static array of 2019 did), plus
 * strongly for the last RECENT tokens: an object made right inside the string — "{$t->getString('x')}",
 * "{$q($value)}" — has no other owner and would be gone before the string is parsed.
 *
 * @internal
 */
final class Registry
{
    private const RECENT = 4096;

    private static int $counter = 0;

    private static ?string $word = null;

    /**
     * @var array<int, object> the last RECENT objects, kept alive
     * @phpstan-ignore property.onlyWritten (holding the references is the purpose)
     */
    private static array $recent = [];

    /** @var WeakMap<object, int>|null */
    private static ?WeakMap $ids = null;

    /** @var array<int, WeakReference<object>> */
    private static array $objects = [];

    public static function token(object $object): string
    {
        $ids = self::$ids ??= new WeakMap();
        $id = $ids[$object] ?? null;

        if ($id === null) {
            $id = ++self::$counter;
            $ids[$object] = $id;
            self::$objects[$id] = WeakReference::create($object);
            self::$recent[$id % self::RECENT] = $object;

            if ($id % 1024 === 0) {
                self::collect();
            }
        }

        return '⟦t:' . self::word() . ':' . $id . '⟧';
    }

    /** What a token looks like; its first group is the object's number. */
    public static function pattern(): string
    {
        return '⟦t:' . self::word() . ':(\d+)⟧';
    }

    /** An object of the library in a text where a value is wanted: PHP has made a string of it. */
    public static function in(string $text): ?object
    {
        return str_contains($text, '⟦t:' . self::word()) && preg_match('/' . self::pattern() . '/u', $text, $m) === 1 ? self::object((int) $m[1]) : null;
    }

    /** The object whose token the text is, and nothing else; null — the text has no object in it. */
    public static function whole(string $text): ?object
    {
        if (self::in($text) === null) {
            return null;
        }

        return preg_match('/^' . self::pattern() . '$/uD', $text, $m) === 1 ? self::object((int) $m[1])
            : throw new \InvalidArgumentException('An expression as a key is alone in it: "{$o->n}", "{$o->n->plus(1)}"; of texts, "{$o->name->concat(\'_x\')}".');
    }

    private static function word(): string
    {
        return self::$word ??= bin2hex(random_bytes(4));
    }

    public static function object(int $id): object
    {
        return (isset(self::$objects[$id]) ? self::$objects[$id]->get() : null)
            ?? throw new LogicException(sprintf(
                'The object %d of a string no longer exists: parse a string soon after building it, while its objects are alive.',
                $id,
            ));
    }

    private static function collect(): void
    {
        self::$objects = array_filter(self::$objects, static fn (WeakReference $r): bool => $r->get() !== null);
    }
}
