<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/**
 * A language whose rules strings are compared by: $users->name->collate(Language::Swedish), in a string of SQL
 * name COLLATE sv. Those both databases order the same way; the rest go by the name the database has for them (docs/functions.md).
 */
enum Language: string
{
    case Afrikaans = 'af';
    case Armenian = 'hy';
    case Basque = 'eu';
    case Belarusian = 'be';
    case Bosnian = 'bs';
    case Bulgarian = 'bg';
    case Catalan = 'ca';
    case Chinese = 'zh';
    case Croatian = 'hr';
    case Czech = 'cs';
    case Danish = 'da';
    case Dutch = 'nl';
    case English = 'en';
    case Esperanto = 'eo';
    case Estonian = 'et';
    case French = 'fr';
    case Galician = 'gl';
    case Georgian = 'ka';
    case German = 'de';
    case Hindi = 'hi';
    case Hungarian = 'hu';
    case Icelandic = 'is';
    case Indonesian = 'id';
    case Irish = 'ga';
    case Italian = 'it';
    case Japanese = 'ja';
    case Kyrgyz = 'ky';
    case Latvian = 'lv';
    case Lithuanian = 'lt';
    case Luxembourgish = 'lb';
    case Malay = 'ms';
    case Mongolian = 'mn';
    case NorwegianBokmal = 'nb';
    case NorwegianNynorsk = 'nn';
    case Polish = 'pl';
    case Portuguese = 'pt';
    case Romanian = 'ro';
    case Russian = 'ru';
    case Serbian = 'sr';
    case SerbianLatin = 'sr_latn';
    case Slovak = 'sk';
    case Slovenian = 'sl';
    case Spanish = 'es';
    case Swahili = 'sw';
    case Swedish = 'sv';
    case Turkish = 'tr';
    case Ukrainian = 'uk';
    case Vietnamese = 'vi';
}
