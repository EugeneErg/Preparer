<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Compiler\Placement\Repeat;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Source\Rows;

/**
 * Which occurrences of one query are computed once, in WITH (docs/queries.md, §1).
 *
 * @internal
 */
final class Sharing
{
    public function __construct(private readonly Unwinding $unwinding)
    {
    }

    /**
     * Occurrences of one query in a tree (the query itself, copy(), reuse()) that read the same rows go
     * to one WITH entry, written from a hidden node of their own (docs/queries.md, §1):
     * - copy() of a query that gives the same rows each time, and every reuse(), share;
     * - copy() of a query with randomness is written in place: evaluated once more, as asked;
     * - the query itself shares when a reuse() of it does, or when its rows are always the same.
     * Only an occurrence in FROM of a query that does not read its outside can be in WITH. One that must
     * share and cannot — a reuse() of rows that could differ — is refused (E15).
     */
    public function planSharing(Node $root): void
    {
        $groups = [];

        foreach ($this->unwinding->tree->descendants($root) as $node) {
            if ($node->isQuery() && !$node->query()->isHandle() && !$node->hidden && $node->parent !== null) {
                $query = $node->query()->getOrigin() ?? $node->query();
                $groups[spl_object_id($query)][] = $node;
            }
        }

        foreach ($groups as $members) {
            $query = $members[0]->query()->getOrigin() ?? $members[0]->query();
            $copies = array_filter($members, static fn (Node $m): bool => $m->query()->getOrigin() !== null);

            if ($copies === []) {
                continue;
            }

            $once = Repeat::differs($query);
            $reused = array_filter($copies, static fn (Node $m): bool => $m->query()->isReuse()) !== [];
            $alone = $this->readsOnlyItself($query);
            $share = [];

            foreach ($members as $member) {
                $isOriginal = $member->query()->getOrigin() === null;
                $must = $once && ($member->query()->isReuse() || ($isOriginal && $reused));
                $wants = !$once || $must;
                $can = $alone && !$member->inline && !$member->isUnionPart() && $member->joinType !== JoinType::Correlate;

                if ($must && !$can) {
                    throw new PlacementException(PlacementError::FeatureNotSupported, $alone
                        ? 'reuse() of a query whose rows could differ, used where WITH cannot be read (EXISTS, IN, a value, a union part).'
                        : 'reuse() of a query whose rows could differ and that reads its outside: WITH cannot hold it, and computing it twice could give other rows.');
                }

                if ($wants && $can) {
                    $share[] = $member;
                }
            }

            if (count($share) < 2) {
                continue; // read once: a subquery as always
            }

            $leader = new Node($query, $root, null, hidden: true);
            $leader->occurrence = true;
            $leader->copyNodes[spl_object_id($query)] = $leader;
            $this->unwinding->tree->buildChildren($leader, $leader);

            foreach ($share as $member) {
                $member->sharedWith = $leader;
                $leader->copyNodes[spl_object_id($member->source)] = $leader;

                foreach ($member->query()->getHandles() as $inner => $handle) {
                    if (isset($leader->copyNodes[$inner])) {
                        $leader->copyNodes[spl_object_id($handle)] = $leader->copyNodes[$inner];
                    }
                }
            }

            $leader->once = $once;
        }
    }

    /** The query reads nothing outside itself: it can be computed apart, in WITH. */
    private function readsOnlyItself(Rows $query): bool
    {
        $inside = [];

        foreach (Walk::allSources($query) as $source) {
            $inside[spl_object_id($source)] = true;
        }

        foreach (Walk::subtreeExpressions($query) as $expression) {
            foreach (Walk::sources($expression) as $source) {
                if (!isset($inside[spl_object_id($source)])) {
                    return false;
                }
            }
        }

        return true;
    }
}
