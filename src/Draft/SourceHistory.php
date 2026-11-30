<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Draft;

/**
 * One source field's history as the journal stores it: its batches' operations, and the index it last checkpointed.
 *
 * @phpstan-import-type Checkpoint from JournalStore
 *
 * @internal the journal's own
 */
final readonly class SourceHistory
{
    public function __construct(
        private JournalStore $store,
        private string $id,
        private string $field,
    ) {}

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->store->sourceEvents($this->id, $this->field);
    }

    /**
     * @param int $revision the revision of the last batch to leave out
     *
     * @return list<array<string, mixed>>
     */
    public function since(int $revision): array
    {
        return $this->store->sourceEvents($this->id, $this->field, $revision);
    }

    /** @return Checkpoint|null */
    public function index(): ?array
    {
        return $this->store->sourceIndex($this->id, $this->field);
    }
}
