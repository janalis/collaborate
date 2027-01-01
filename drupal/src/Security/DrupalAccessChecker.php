<?php

declare(strict_types=1);

namespace Drupal\collaborate\Security;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\TypedData\TranslatableInterface;
use Janalis\Collaborate\Access\RecordDraftAccessCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Whether an account may share the draft of an entity form: the `use collaborate` permission, and for a new
 * record the entity's create access to its bundle. An edit form is rendered only to an account its entity's update
 * access admits; every draft request checks that update access again on the record its grant signs, so a headless
 * session ({@see \Janalis\Collaborate\Draft\HeadlessDraft}) may share one too. The draft's class is
 * `<entity type>:<bundle>`, or `<entity type>:<bundle>:<langcode>` for a translation
 * ({@see \Drupal\collaborate\Bridge\EntityForms::draftClass()}).
 */
final readonly class DrupalAccessChecker implements RecordDraftAccessCheckerInterface
{
    /** @param string $role the collaboration permission (`collaborate.role`), as every other gate of the module reads it */
    public function __construct(
        private EntityTypeManagerInterface $entities,
        private string $role = 'use collaborate',
    ) {}

    public function canEdit(UserInterface $user, string $permission, string $entityClass): bool
    {
        if (!$user instanceof DrupalUser || !$user->account->hasPermission($this->role)) {
            return false;
        }
        [$type, $bundle] = explode(':', $entityClass, 3) + [1 => null];
        if (!$this->entities->hasDefinition($type)) {
            return false;
        }
        if (self::CREATE !== $permission) {
            return true;
        }

        return $this->entities->getAccessControlHandler($type)->createAccess($bundle, $user->account);
    }

    /** A new record is the bundle's, checked by {@see canEdit()}; an existing one must still be of the bundle its grant
     * names and give the account update access.
     */
    public function canEditRecord(UserInterface $user, string $permission, string $entityClass, ?string $identity): bool
    {
        if (self::CREATE === $permission) {
            return null === $identity;
        }
        if (null === $identity || !$user instanceof DrupalUser) {
            return false;
        }
        $parts = explode(':', $entityClass, 3);
        $type = $parts[0];
        $bundle = $parts[1] ?? null;
        $langcode = $parts[2] ?? null;
        if (!$this->entities->hasDefinition($type)) {
            return false;
        }
        $entity = $this->entities->getStorage($type)->load($identity);
        if (null === $entity || $entity->bundle() !== $bundle) {
            return false;
        }
        // A translation being added is not stored yet: the entity's own access stands for it.
        if (null !== $langcode && $entity instanceof TranslatableInterface && $entity->hasTranslation($langcode)) {
            $entity = $entity->getTranslation($langcode);
        }

        return $entity->access('update', $user->account);
    }
}
