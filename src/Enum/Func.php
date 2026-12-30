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
    case Truncate = 'truncate';
    case Exp = 'exp';
    case Ln = 'ln';
    /** of a base, then of what: LOG(2, x) */
    case Log = 'log';
    /** of a degree */
    case Root = 'root';
    case Sin = 'sin';
    case Cos = 'cos';
    case Tan = 'tan';
    case Asin = 'asin';
    case Acos = 'acos';
    case Atan = 'atan';
    case Atan2 = 'atan2';
    case Degrees = 'degrees';
    case Radians = 'radians';
    case Pi = 'pi';
    // of whole numbers
    case Gcd = 'gcd';
    case Lcm = 'lcm';
    case Factorial = 'factorial';
    case ToHex = 'to_hex';
    /** into which of so many equal parts from one number to another it falls: the number, the ends, how many */
    case WidthBucket = 'width_bucket';
    // bits of whole numbers
    case BitCount = 'bit_count';
    case BitAnd = 'bit_and';
    case BitOr = 'bit_or';
    case BitXor = 'bit_xor';
    case BitNot = 'bit_not';
    case ShiftLeft = 'shift_left';
    case ShiftRight = 'shift_right';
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
    /** the code of the first character in Unicode, and the character of a code */
    case Ascii = 'ascii';
    case Chr = 'chr';
    case Repeat = 'repeat';
    /** the option: the number of the part, when it is known, and whether the separator is known not to be empty (SplitPart) */
    case SplitPart = 'split_part';
    /** a string cut into an array of strings; '' is no elements */
    case SplitToArray = 'split_to_array';
    /** the elements in one string, NULLs left out; of an array of strings */
    case JoinArray = 'join_array';
    case ConcatWs = 'concat_ws';
    case Overlay = 'overlay';
    /** letters one for one; the option: both lists as JSON, when they are known */
    case Translate = 'translate';
    case Initcap = 'initcap';
    // the option: the Encoding, then b when the value is bytes and not a text
    case Encode = 'encode';
    case Decode = 'decode';
    case OctetLength = 'octet_length';
    // in hex digits; the option: the bits of sha2, then b when the value is bytes and not a text
    case Md5 = 'md5';
    case Sha1 = 'sha1';
    case Sha2 = 'sha2';
    case Ilike = 'ilike';
    /** a string compared by the rules of a language, its option 'language:sv', or by those of a name, 'name:my_rules' */
    case Collate = 'collate';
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
    case CurrentTime = 'current_time';
    case CurrentUser = 'current_user';
    /** a time of day moved by $1 of its option: hour, minute, second or microsecond; on around the clock */
    case AddTime = 'add_time';
    /** the microseconds from $1 to $0 within one day */
    case TimeDiff = 'time_diff';
    /** the time on the session's clocks */
    case LocalTimestamp = 'localtimestamp';
    /** of a year, a month and a day; then of an hour, a minute and seconds */
    case MakeDate = 'make_date';
    case MakeTimestamp = 'make_timestamp';
    /** the moment so many seconds after 1970 */
    case ToTimestamp = 'to_timestamp';
    /** a text as a date, its option by DateFormat; what is not written so fails */
    case ParseDate = 'parse_date';
    case LastDay = 'last_day';
    /** the beginning of the period, so long, it is in: the length in microseconds, the date, where they are counted from; the option: moment, clock or nothing — not known */
    case DateBin = 'date_bin';
    case DateTrunc = 'date_trunc';
    /** a date as text, its option by DateFormat */
    case Format = 'format';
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
    // JSON made of values: keys and values one after another; the option 'absent' leaves NULLs out
    case JsonObject = 'json_object';
    case JsonArray = 'json_array';
    case JsonGet = 'json_get';
    case JsonNumber = 'json_number';
    case JsonString = 'json_string';
    case JsonBool = 'json_bool';
    case JsonKind = 'json_kind';
    case JsonMerge = 'json_merge';
    // json @> json; the option is the shape of the second one (JsonShape), null — not known
    case JsonContains = 'json_contains';
    // members and elements set (JsonPatch): the JSON, then the keys and the values; the option says which of them is where
    case JsonSet = 'json_set';
    /** a member or an element taken away: the JSON, then the way to it, as of JsonGet; what is not there changes nothing */
    case JsonRemove = 'json_remove';
    /** members that are JSON null taken away, at any depth */
    case JsonStripNulls = 'json_strip_nulls';
    /** the elements of a list are counted; of anything else — a failure */
    case JsonLength = 'json_array_length';
    /** names and values of the members of an object, two arrays in one order; of anything else — a failure */
    case JsonKeys = 'json_keys';
    case JsonValues = 'json_values';
    // SQL/JSON of the standard; the option is JSON: {"strict": bool, "type": SqlType, "null": bool}
    case JsonValue = 'json_value';
    case JsonExists = 'json_exists';
    case JsonQuery = 'json_query';
    // ranges (docs/ranges.md): option range<element>, |bounds for a range built
    case RangeMake = 'range_make';
    case RangeEmpty = 'range_empty';
    case RangeContains = 'range_contains';
    case RangeHas = 'range_has';
    case RangeOverlaps = 'range_overlaps';
    case RangeLower = 'range_lower';
    case RangeUpper = 'range_upper';
    case RangeLowerIn = 'range_lower_in';
    case RangeUpperIn = 'range_upper_in';
    case RangeLowerEndless = 'range_lower_endless';
    case RangeUpperEndless = 'range_upper_endless';
    case RangeIsEmpty = 'range_is_empty';
    case RangeBefore = 'range_before';
    case RangeAdjacent = 'range_adjacent';
    case RangeEndsNotAfter = 'range_ends_not_after';
    case RangeStartsNotBefore = 'range_starts_not_before';
    case RangeUnion = 'range_union';
    case RangeIntersect = 'range_intersect';
    case RangeMinus = 'range_minus';
    case MultiMake = 'range_multi_make';
    case RangeMerge = 'range_merge';
    case InetWithin = 'inet_within';
    case InetWithinOrEquals = 'inet_within_or_equals';
    case InetOverlaps = 'inet_overlaps';
    case InetHost = 'inet_host';
    case InetMasklen = 'inet_masklen';
    case InetFamily = 'inet_family';
    case InetNetwork = 'inet_network';
    case InetBroadcast = 'inet_broadcast';
    case InetNetmask = 'inet_netmask';
    case InetHostmask = 'inet_hostmask';
    case InetSetMasklen = 'inet_set_masklen';
    case InetPlus = 'inet_plus';
    /** A figure from its WKB (hex) and SRID (docs/geometry.md). */
    case GeometryValue = 'geometry_value';
    /** A point of a plane from its x and y; that point as a figure, a figure as that point (docs/geometry.md). */
    case PointValue = 'point_value';
    case PointToGeometry = 'point_to_geometry';
    case GeometryToPoint = 'geometry_to_point';
    /** A figure of a plane (the option: polygon, open, closed, segment) from its points, x y,x y; it (its type) as a figure. */
    case PlaneValue = 'plane_value';
    case PlaneToGeometry = 'plane_to_geometry';
    case PathIsClosed = 'path_is_closed';
    // a circle and an endless line (docs/geometry.md); the option: what a circle meets, 'point' or 'circle'
    case CircleCenter = 'circle_center';
    case CircleRadius = 'circle_radius';
    case CircleArea = 'circle_area';
    case CircleContains = 'circle_contains';
    case CircleDistance = 'circle_distance';
    case CircleWithin = 'circle_within';
    case LineDistance = 'line_distance';
    // figures (docs/geometry.md); the option: 'earth' (SRID 4326), 'plane', null — known when run
    case GeoDistance = 'geo_distance';
    case GeoSphereDistance = 'geo_sphere_distance';
    case GeoArea = 'geo_area';
    case GeoLength = 'geo_length';
    case GeoContains = 'geo_contains';
    case GeoIntersects = 'geo_intersects';
    case GeoWithinDistance = 'geo_within_distance';
    case GeoX = 'geo_x';
    case GeoY = 'geo_y';
    case GeoSrid = 'geo_srid';
    case GeoZ = 'geo_z';
    case GeoM = 'geo_m';
    case GeoDistance3d = 'geo_distance_3d';
    /** The figure, said to be of a dimension (the option): another one fails. */
    case GeoAs = 'geo_as';
    /** The figure without its height and measure. */
    case GeoFlat = 'geo_flat';
    case InetDistance = 'inet_distance';
    case SetMask = 'set_mask';
    case SetHasAny = 'set_has_any';
    case SetHasAll = 'set_has_all';
    case SetWith = 'set_with';
    case SetWithout = 'set_without';
    case SetCount = 'set_count';
    case IsJson = 'is_json';
    /** x IS TRUE, x IS FALSE of the standard, the option: never unknown. */
    case Is = 'is';
    /** (start, end) OVERLAPS (start, end) of the standard. */
    case Overlaps = 'overlaps';
    // arrays (docs/arrays.md); the option is the element's SqlType, written by its value
    /** a[i], from 1; outside — a failure (the standard's array element error). */
    case ArrayAt = 'array_at';
    /** The same of a list read from JSON: past its end NULL, as a member that is not there. */
    case JsonArrayAt = 'array_at_json';
    case ArrayCount = 'array_count';
    /** All but the last n; n below 0 or above the count — a failure. */
    case ArrayTrim = 'array_trim';
    case ArrayConcat = 'array_concat';
    /** a with its i-th element set, as SET a[i] = x: past the end the array grows, NULLs between. */
    case ArrayWith = 'array_with';
    /** To an array of another element type: the option is that element's SqlType. */
    case ArrayCast = 'array_cast';
    /** An array as a JSON array (docs/arrays.md): numbers, strings, booleans; dates as ISO strings. */
    case ArrayToJson = 'array_to_json';
    /** A JSON array as an array of the option's type: another value, or an element of another kind, fails. */
    case ArrayFromJson = 'array_from_json';
    /** = of the standard: element by element, NULL where it depends on a NULL. */
    case ArrayEquals = 'array_equals';
    /** a < b and the like: by the first elements that are not equal; NULL where a NULL decides; shorter first. */
    case ArrayLess = 'array_less';
    case ArrayLessOrEquals = 'array_less_or_equals';
    case ArrayGreater = 'array_greater';
    case ArrayGreaterOrEquals = 'array_greater_or_equals';
    /** x = ANY (a): as IN. */
    case ArrayHas = 'array_has';
    /** Every element of b is in a, each as has(). */
    case ArrayContains = 'array_contains';
    /** Some element of b is in a, each as has(). */
    case ArrayOverlaps = 'array_overlaps';
}
