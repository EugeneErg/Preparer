<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/**
 * What a text has to look like to be read as something else, the same in every database.
 *
 * @internal
 */
final class Texts
{
    /** The words of a boolean, as PostgreSQL reads them. */
    public const TRUE_WORDS = "'t', 'tr', 'tru', 'true', 'y', 'ye', 'yes', 'on', '1'";

    public const FALSE_WORDS = "'f', 'fa', 'fal', 'fals', 'false', 'n', 'no', 'of', 'off', '0'";

    /** A date as the standard writes it, with a time or without: what text is made a date. */
    public const DATE_TEXT = '^[[:space:]]*[0-9]{4}-[0-9]{2}-[0-9]{2}([ T][0-9]{2}:[0-9]{2}(:[0-9]{2}([.][0-9]{1,6})?)?)?[[:space:]]*$';

    /** A time of day, to 24:00: what text is made one. */
    public const TIME_TEXT = '^[[:space:]]*(([01]?[0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9]([.][0-9]{1,6})?)?|24:00(:00)?)[[:space:]]*$';

    /** A number written in a JSON string, as JSON_VALUE takes it (no backslashes: MySQL's literals would eat them). */
    public const JSON_NUMBER = '^[[:space:]]*[+-]?([0-9]+[.]?[0-9]*|[.][0-9]+)([eE][+-]?[0-9]+)?[[:space:]]*$';
}
