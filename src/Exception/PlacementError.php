<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Exception;

/** The ambiguities we refuse to guess. Codes match docs/placement.md, §4. */
enum PlacementError: string
{
    case SourceUsedTwice = 'E1';
    case SourceNotInQuery = 'E2';
    case DependencyCycle = 'E3';
    case LiftThroughDistinctOrGroup = 'E4';
    case UngroupedNextToAggregate = 'E5';
    case AggregateInsideOwnContext = 'E6';
    case LateralNotSupported = 'E7';
    case NoSuchUnionColumn = 'E8';
    case AutoColumnInDistinctUnion = 'E9';
    case JoinTypeNotSupported = 'E11';
    case ValueFromFilter = 'E12';
    case ReturningNotSupported = 'E13';
    case TypeUnknown = 'E14';
    case FeatureNotSupported = 'E15';
    case ParamInDdl = 'E16';
    case WindowInFilter = 'E17';
    case AmbiguousCopy = 'E18';
    case MergeByParts = 'E19';

    public function hint(): string
    {
        return match ($this) {
            self::SourceUsedTwice => 'Use $source->copy() for the second occurrence.',
            self::SourceNotInQuery => 'Add the source with from().',
            self::DependencyCycle => 'Two branches refer to each other; break the cycle.',
            self::LiftThroughDistinctOrGroup => 'Group or aggregate the value before using it outside.',
            self::UngroupedNextToAggregate => 'Add the value to groupBy() or aggregate it.',
            self::AggregateInsideOwnContext => 'An aggregate cannot be used inside the query it counts.',
            self::LateralNotSupported => 'LATERAL is needed here, but the dialect (or RIGHT/FULL JOIN) does not allow it; rewrite the query.',
            self::NoSuchUnionColumn => 'No part of the union selects this column.',
            self::AutoColumnInDistinctUnion => 'Select the column in the union parts explicitly, or use UNION ALL.',
            self::JoinTypeNotSupported => 'No such join here: UPDATE/DELETE take Inner and Left (filter, value) and Correlate (value) sources: every row changed is of the target.',
            self::ValueFromFilter => 'A subquery used in exists() only answers yes/no; put it into from() to take values from it.',
            self::ReturningNotSupported => 'MySQL has no RETURNING: Connection reads the rows by their key around the change, in one transaction (docs/returning.md).',
            self::FeatureNotSupported => 'The dialect cannot do this, and it cannot be emulated without changing what it means.',
            self::ParamInDdl => 'DDL takes no parameters: give the value itself, not a :name to bind later.',
            self::WindowInFilter => 'A window function exists only after its query filters and groups: put the query into from() of another and filter there on the value.',
            self::AmbiguousCopy => 'Several copies of the query are in reach and the query itself is not: take the source through one of them, $copy->of($source).',
            self::MergeByParts => 'MySQL has no MERGE: run the query itself by execute() of Connection, which does it by a few statements of one transaction (docs/merge.md).',
            self::TypeUnknown => 'The type is needed here: say it where the column is read, $table->column(\'at\', Column::point()), or describe the table (docs/ddl.md).',
        };
    }
}
