<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Ddl\CreateCollation;
use EugeneErg\Preparer\Enum\Language;

/**
 * The rules of a language as each database names them. Compared letter by letter: MySQL has rules of its own for some languages,
 * and its common ones do for others, German of a dictionary among them (utf8mb4_de_pb_… is of a phone book).
 *
 * @internal
 */
final class Collations
{
    public static function postgres(Language $language): string
    {
        return self::tag($language) . '-x-icu';
    }

    /** The language as BCP 47 and ICU write it. */
    public static function tag(Language $language): string
    {
        return $language === Language::SerbianLatin ? 'sr-Latn' : $language->value;
    }

    /** The locale of ICU with what is changed in the rules of the language: en-u-kn-true-ks-level2. */
    public static function locale(CreateCollation $rules): string
    {
        $changes = ($rules->numeric ? '-kn-true' : '')
            . match (true) {
                $rules->ignoreAccents => '-ks-level1' . ($rules->ignoreCase ? '' : '-kc-true'),
                $rules->ignoreCase => '-ks-level2',
                default => '',
            }
            . ($rules->upperFirst ? '-kf-upper' : '');

        return self::tag($rules->language) . ($changes === '' ? '' : '-u' . $changes);
    }

    /**
     * What a locale says; null — something our rules do not have.
     *
     * @return array{language: Language, numeric: bool, ignoreCase: bool, ignoreAccents: bool, upperFirst: bool}|null
     */
    public static function read(string $locale): ?array
    {
        [$tag, $changes] = explode('-u-', $locale, 2) + [1 => ''];
        $language = array_values(array_filter(Language::cases(), static fn (Language $l): bool => strcasecmp(self::tag($l), $tag) === 0))[0] ?? null;
        $said = [];

        foreach ($changes === '' ? [] : array_chunk(explode('-', $changes), 2) as $pair) {
            $said[$pair[0]] = $pair[1] ?? 'true';
        }

        $level = $said['ks'] ?? 'level3';
        $known = [
            'kn' => ['true', 'false'], 'kc' => ['true', 'false'], 'kf' => ['upper', 'false'], 'ks' => ['level1', 'level2', 'level3'],
        ];

        foreach ($said as $key => $value) {
            if (!in_array($value, $known[$key] ?? [], true)) {
                return null;
            }
        }

        $case = ($said['kc'] ?? 'false') === 'true';

        return $language === null || $case && $level !== 'level1' ? null : [
            'language' => $language,
            'numeric' => ($said['kn'] ?? 'false') === 'true',
            'ignoreCase' => $level !== 'level3' && !$case,
            'ignoreAccents' => $level === 'level1',
            'upperFirst' => ($said['kf'] ?? 'false') === 'upper',
        ];
    }

    public static function mySql(Language $language): string
    {
        return 'utf8mb4_' . match ($language) {
            Language::Bosnian,
            Language::Bulgarian,
            Language::Chinese,
            Language::Croatian,
            Language::Czech,
            Language::Danish,
            Language::Esperanto,
            Language::Estonian,
            Language::Galician,
            Language::Hungarian,
            Language::Icelandic,
            Language::Latvian,
            Language::Lithuanian,
            Language::NorwegianBokmal,
            Language::NorwegianNynorsk,
            Language::Polish,
            Language::Romanian,
            Language::Russian,
            Language::SerbianLatin,
            Language::Slovak,
            Language::Slovenian,
            Language::Spanish,
            Language::Swedish,
            Language::Turkish,
            Language::Vietnamese => $language->value . '_',
            Language::Mongolian => 'mn_cyrl_',
            // Cyrillic letters before Latin ones, as these languages have it too
            Language::Belarusian, Language::Kyrgyz, Language::Serbian, Language::Ukrainian => 'ru_',
            Language::Japanese => 'ja_',
            default => '',
        } . '0900_as_cs' . ($language === Language::Japanese ? '_ks' : '');
    }

    /** The version of MySQL that has them. */
    public static function since(Language $language): string
    {
        return match ($language) {
            Language::Bosnian, Language::Bulgarian, Language::Galician, Language::Mongolian, Language::NorwegianBokmal, Language::NorwegianNynorsk, Language::SerbianLatin => '8.0.30',
            Language::Chinese => '8.0.16',
            default => '8.0.0',
        };
    }
}
