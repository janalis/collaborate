<?php

declare(strict_types=1);

namespace Drupal\collaborate\Bridge;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Janalis\Collaborate\Draft\DraftAccess;
use Janalis\Collaborate\Updates\SavedChanges;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * What an entity save changed, as the {@see SavedChanges} the bundle's {@see \Janalis\Collaborate\Updates\UpdatesSubscriber}
 * announces once the response is ready: the entity type, which the listings marked with it refresh for
 * (`data-collaborate-page="node:index"`), and the drafts of the entity's form and its translations', whose
 * editors hear they were saved elsewhere. An entity a paragraph or a media belongs to is told of too, through the entity it references.
 */
final readonly class EntityChanges
{
    public function __construct(
        private RequestStack $requests,
        private DraftAccess $access,
        private bool $enabled = true,
    ) {}

    public function changed(EntityInterface $entity): void
    {
        $request = $this->requests->getMainRequest();
        if (!$this->enabled || null === $request) {
            return;
        }
        $type = $entity->getEntityTypeId();
        SavedChanges::data($request, $type);
        $id = $entity->id();
        if (null === $id || '' === (string) $id) {
            return;
        }
        // A save may change what its translations share: each one's draft is told.
        $drafts = [$this->access->draftId($type . ':' . $entity->bundle(), (string) $id)];
        if ($entity instanceof ContentEntityInterface) {
            foreach ($entity->getTranslationLanguages(false) as $language) {
                $translation = $entity->getTranslation($language->getId());
                $drafts[] = $this->access->draftId(EntityForms::draftClass($translation), (string) $id);
            }
        }
        SavedChanges::records($request, ...$drafts);
    }
}
