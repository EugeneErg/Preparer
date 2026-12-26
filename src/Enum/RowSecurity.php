<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/**
 * Whether the policies of a table are asked, new AlterTable($orders, rowSecurity: RowSecurity::Forced) (docs/policies.md). PostgreSQL's.
 */
enum RowSecurity: string
{
    /** policies are kept, and not asked */
    case Off = 'DISABLE';

    /** asked of everyone but the owner of the table */
    case On = 'ENABLE';

    /** of the owner too */
    case Forced = 'FORCE';

    /** the owner is let through again; the rest as it was */
    case NotForced = 'NO FORCE';
}
