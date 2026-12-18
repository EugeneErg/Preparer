<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

enum TypeKind
{
    case SmallInt;
    case Integer;
    case BigInt;
    case Decimal;
    case Real;
    case Double;
    case Varchar;
    case Char;
    case Text;
    case Boolean;
    case Date;
    case Time;
    case Timestamp;
    case TimestampTz;
    case Json;
    case Uuid;
    case Binary;
    case Raw;
}
