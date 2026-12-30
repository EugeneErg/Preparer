<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Compiler\Placement\Repeat;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Query\Change;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Recursive;
use InvalidArgumentException;

/**
 * WITH of a statement: queries shared by their readers, and recursive ones. One for the whole statement.
 *
 * @internal
 */
final class Entries
{
    private int $cteCounter = 0;

    /** @var array<int, array{entry: Plain\With, leader: ?Node, owner: ?Unwinding}> */
    private array $with = [];

    /** @var list<Plain\With> */
    private array $writing = [];

    /** @var array<int, Plain\With> */
    private array $recursiveSelf = [];

    private bool $isRecursive = false;

    /** @param \WeakMap<InsertQuery|ModifyingQuery, Plain\Select>|null $made changes made already: what reads their rows */
    public function __construct(private readonly Aliases $aliases, private readonly ?\WeakMap $made = null)
    {
    }

    /** The rows a change returns: made in WITH, or made before. */
    public function changed(Changed $source): Plain\With|Plain\Select
    {
        $change = $source->change;

        if (isset($this->made[$change])) {
            return $this->made[$change];
        }

        $entry = $this->entry(spl_object_id($change), null, []);
        $entry->written = $change instanceof InsertQuery || $change instanceof ModifyingQuery || $change instanceof MergeQuery ? $change : throw new \LogicException('Unknown change.'); // written last, when what is taken of its rows is known

        return $entry;
    }

    /** The changes whose readers are all written. */
    private function writeChanges(): bool
    {
        $waiting = array_filter(array_column($this->with, 'entry'), static fn (Plain\With $e): bool => $e->written !== null && $e->change === null);

        foreach ($waiting as $entry) {
            foreach ($waiting as $other) {
                if ($other !== $entry && $other->written !== null && $entry->written !== null && self::reads($other->written, $entry->written)) {
                    continue 2;
                }
            }

            $change = $entry->written ?? throw new \LogicException('No change.');
            $change->takeAny();
            $this->writing[] = $entry;
            $changes = (new Unwinding($this->aliases, $this))->changes;
            $entry->change = match (true) {
                $change instanceof InsertQuery => $changes->insert($change),
                $change instanceof MergeQuery => $changes->merge($change),
                default => $changes->modify($change),
            };
            array_pop($this->writing);

            return true;
        }

        return false;
    }

    /** The rows of $change are among those $reader is of, or of another change it reads. */
    private static function reads(Change $reader, Change $change): bool
    {
        $rows = new Rows();

        if ($reader instanceof InsertQuery) {
            $reader->source === null ? null : $rows->from($reader->source);
            $rows = $rows->listed($reader->getSet());
        } elseif ($reader instanceof MergeQuery) {
            $rows->from($reader->using);
        } elseif ($reader instanceof ModifyingQuery) {
            foreach ($reader->getJoins() as $join) {
                $rows->from($join->source);
            }

            foreach ($reader->getWhere() as $condition) {
                $rows->where($condition);
            }

            $rows = $rows->listed([...$reader->getReturning(), ...$reader instanceof UpdateQuery ? $reader->getSet() : []]);
        }

        foreach (Walk::allSources($rows) as $source) {
            if ($source instanceof Changed && ($source->change === $change || self::reads($source->change, $change))) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $columns */
    public function entry(int $id, ?string $name, array $columns, ?Node $leader = null, ?Unwinding $owner = null): Plain\With
    {
        if (!isset($this->with[$id])) {
            $name ??= 'w' . ++$this->cteCounter;

            foreach ($this->with as ['entry' => $entry]) {
                if ($entry->name === $name) {
                    throw new InvalidArgumentException(sprintf('Two different queries are named "%s" in WITH.', $name));
                }
            }

            $this->with[$id] = ['entry' => new Plain\With($name, $columns, $leader?->once), 'leader' => $leader, 'owner' => $owner];
        }

        return $this->read($this->with[$id]['entry']);
    }

    /** Read inside the body of another entry, it stands before that one. */
    private function read(Plain\With $entry): Plain\With
    {
        $writing = $this->writing;
        $current = $writing[count($writing) - 1] ?? null;

        if ($current !== null && $current !== $entry) {
            $current->reads[spl_object_id($entry)] = $entry;
        }

        return $entry;
    }

    /**
     * A copy() with randomness has an entry of its own; while an entry is made, the step's reference to itself means
     * that entry.
     */
    public function recursive(Recursive $source): Plain\With
    {
        $definition = $source->getDefinition();
        $definitionId = spl_object_id($definition);

        if (isset($this->recursiveSelf[$definitionId])) {
            return $this->read($this->recursiveSelf[$definitionId]);
        }

        $separate = $source->isSeparate()
            && (Repeat::differs($definition->query) || Repeat::differs($definition->step));
        $columns = array_map('strval', array_keys($definition->query->getSelect()));
        $entry = $this->entry($separate ? spl_object_id($source) : $definitionId, $separate ? null : $definition->name, $columns);
        $this->isRecursive = true;

        if ($entry->body === null) {
            $this->writing[] = $entry;
            $this->recursiveSelf[$definitionId] = $entry;

            try {
                $entry->distinct = $definition->distinct;
                $entry->cycle = $definition->cycle;
                $entry->looped = $definition->looped;
                $entry->body = $this->part($definition->query, $columns);
                $entry->step = $this->part($definition->step, $columns);
            } finally {
                unset($this->recursiveSelf[$definitionId]);
                array_pop($this->writing);
            }
        }

        return $entry;
    }

    /** A column of the tree read: one that CYCLE or SEARCH makes is there for those who read the rows, not for the step. */
    public function readColumn(Field $field): void
    {
        if (!$field->source instanceof Recursive) {
            return;
        }

        $definition = $field->source->getDefinition();
        $order = $definition->orders[$field->name] ?? null;

        if ($order === null && $field->name !== $definition->looped) {
            return;
        }

        if (isset($this->recursiveSelf[spl_object_id($definition)])) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'The step reads the rows found so far, not whether they are met again or their order: those are of the whole tree.');
        }

        if ($order !== null) {
            $this->recursive($field->source)->orders[$field->name] = $order;
        }
    }

    /**
     * A query apart from this one, with these columns in this order; a bare value there is typed: the column has that
     * type in every row.
     *
     * @param list<string> $columns
     */
    private function part(Rows $query, array $columns): Plain\Select
    {
        $child = new Unwinding($this->aliases, $this);
        $node = $child->tree->tree($query);

        return $child->queries->build($node, static function () use ($child, $node, $query, $columns): array {
            $list = [];

            foreach ($columns as $c) {
                $value = $child->values->at($node, $query->getSelect()[$c]->expression);
                $list[$c] = $value instanceof Plain\Constant ? new Plain\Typed($value) : $value;
            }

            return $list;
        });
    }

    /** @return list<Plain\With> */
    public function entries(): array
    {
        // Shared queries are made last: by now every value lifted out of them is known.
        do {
            $missing = $this->writeChanges();

            foreach ($this->with as ['entry' => $entry, 'leader' => $leader, 'owner' => $owner]) {
                if ($entry->body === null && $entry->written === null && $leader !== null && $owner !== null) {
                    $missing = true;
                    $this->writing[] = $entry;
                    $entry->body = $owner->queries->build($leader);
                    array_pop($this->writing);
                }
            }
        } while ($missing); // a body may read other shared queries

        // Each entry after the ones it reads; otherwise in order of first use.
        $ordered = [];

        while (count($ordered) < count($this->with)) {
            foreach ($this->with as ['entry' => $entry]) {
                if (!isset($ordered[spl_object_id($entry)]) && array_diff_key($entry->reads, $ordered) === []) {
                    $ordered[spl_object_id($entry)] = $entry;
                    continue 2;
                }
            }

            throw new PlacementException(PlacementError::DependencyCycle, 'Queries in WITH read each other.');
        }

        return array_values($ordered);
    }

    public function isRecursive(): bool
    {
        return $this->isRecursive;
    }
}
