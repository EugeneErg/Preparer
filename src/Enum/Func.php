<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/**
 * Functions rendered by each dialect so that they mean the same (docs/functions.md). Where the
 * databases differ, the dialect writes what gives the same result.
 */
enum Func: string
{
    // numbers
    case Round = 'round';
    case Abs = 'abs';
    case Floor = 'floor';
    case Ceil = 'ceil';
    case Mod = 'mod';
    case Power = 'power';
    case Sqrt = 'sqrt';
    case Sign = 'sign';
    // strings
    case Substring = 'substring';
    case Trim = 'trim';
    case Ltrim = 'ltrim';
    case Rtrim = 'rtrim';
    case Replace = 'replace';
    case Position = 'position';
    case Left = 'left';
    case Right = 'right';
    case Lpad = 'lpad';
    case Rpad = 'rpad';
    case Reverse = 'reverse';
    case Ilike = 'ilike';
    case RegexMatch = 'regex_match';
    case RegexReplace = 'regex_replace';
    case RegexSubstr = 'regex_substr';
    // any type
    case Nullif = 'nullif';
    case Greatest = 'greatest';
    case Least = 'least';
    case Cast = 'cast';
    case Grouping = 'grouping';
    case IsNotTrue = 'is_not_true';
    case Same = 'same';
    // dates
    case CurrentDate = 'current_date';
    case DateTrunc = 'date_trunc';
    case AddInterval = 'add_interval';
    case Diff = 'diff';
    case DayOfWeek = 'day_of_week';
    /** The number itself when it is whole, else a failure: months times or divided by a number. */
    case Whole = 'whole';
    // a mixed interval, months · 10²⁰ + microseconds (docs/intervals.md)
    case IntervalOf = 'interval_of';
    case IntervalMonths = 'interval_months';
    case IntervalTime = 'interval_time';
    case IntervalCompare = 'interval_compare';
    // JSON: the value is read as JSON whatever its storage; a value of another kind fails
    case JsonGet = 'json_get';
    case JsonNumber = 'json_number';
    case JsonString = 'json_string';
    case JsonBool = 'json_bool';
    case JsonKind = 'json_kind';
    // SQL/JSON of the standard; the option is JSON: {"strict": bool, "type": SqlType, "null": bool}
    case JsonValue = 'json_value';
    case JsonExists = 'json_exists';
    case IsJson = 'is_json';
}
