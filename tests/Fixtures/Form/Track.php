<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Fixtures\Form;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/** An entry of an {@see Album}. */
#[ORM\Entity]
#[ORM\Table(name: 'form_fixture_track')]
class Track
{
    /** The title its validation refuses. */
    public const string REFUSED = 'Refused';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Album::class, inversedBy: 'tracks')]
        public ?Album $album = null,
        #[ORM\Column]
        #[Assert\NotIdenticalTo(self::REFUSED)]
        public string $title = '',
    ) {}
}
