<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * The index of a source field's history, as of one of its batches: an append places its edits from there instead of
 * replaying the whole history, and the field's own row stays the size of its text.
 */
#[ORM\Entity]
#[ORM\Table(name: 'collaborate_draft_source_index')]
class DraftSourceIndex
{
    #[ORM\Id]
    #[ORM\Column(name: 'draft_id', length: 64)]
    public string $draftId;

    /** Form names are case-sensitive. */
    #[ORM\Id]
    #[ORM\Column(length: 512, options: ['collation' => 'utf8mb4_bin'])]
    public string $field;

    /** @var array<string, mixed> the index, the text it renders, and the revision of the last batch it includes */
    #[ORM\Column(type: 'json')]
    public array $state = [];
}
