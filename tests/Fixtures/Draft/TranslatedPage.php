<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Fixtures\Draft;

use Gedmo\Mapping\Annotation\Translatable;

/** A parent class that keeps its translated property private, as a mapped superclass may. */
abstract class TranslatedPage
{
    #[Translatable]
    private string $title = '';

    private string $slug = '';

    public function getTitle(): string
    {
        return $this->title . $this->slug;
    }
}
