<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Fixtures\Form;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/** A record whose entries live and die with it: Doctrine deletes the row of an entry its collection no longer holds. */
#[ORM\Entity]
#[ORM\Table(name: 'form_fixture_album')]
class Album
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    /** @var Collection<array-key, Track> */
    #[ORM\OneToMany(targetEntity: Track::class, mappedBy: 'album', cascade: ['persist'], orphanRemoval: true)]
    #[Assert\Valid]
    public Collection $tracks;

    public function __construct()
    {
        $this->tracks = new ArrayCollection();
    }
}
