<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/**
 * A row of RowsList: its values as JSON of texts, as the database would give them one by one. JSON has numbers of its own,
 * and 12.50 would come as 12.5.
 *
 * @internal
 */
final readonly class RowTexts extends FunctionCall
{
    public function sqlType(): SqlType
    {
        return SqlType::Json;
    }
}
