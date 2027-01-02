<?php

declare(strict_types=1);

namespace Drupal\collaborate\Bridge;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Entity\ContentEntityFormInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Render\Element;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Janalis\Collaborate\Draft\DraftAccess;

/**
 * What a page loaded of its record that its draft does not carry, as a digest only this site computes.
 *
 * A page posts back the one it was given. The same digest of the record as stored at the save tells that whatever
 * was saved meanwhile is in the draft, which the page followed: the save may go on from the stored record. Any
 * other leaves Drupal to refuse a page older than its record.
 *
 * It covers the form's controls out of the draft by what they start from, and the entity's values no control of
 * the form holds: every translation's, and the entities' its widgets edit in place (paragraphs). What it cannot
 * tell apart counts as out of the draft: the cost is a refusal, never a lost change.
 *
 * @phpstan-import-type SchemaField from DraftAccess
 */
final readonly class LoadedRecord
{
    /** The hidden control a page posts its digest in. */
    public const string CONTROL = '_collaborate_loaded';

    /** Form API's own, and the stamp itself. */
    private const array INTERNAL = ['form_build_id', 'form_token', 'form_id', 'op', 'changed'];

    /** Elements that hold no value of the record. */
    private const array VALUELESS = ['submit', 'button', 'image_button', 'token'];

    public function __construct(
        private PrivateKey $key,
    ) {}

    /**
     * What a page posts back: the stamp of what it loaded, and its digest. A form shown again keeps those it
     * posted; one of what is not stored yet, an entity or a translation, has none.
     *
     * @param array<array-key, mixed>    $form
     * @param array<string, SchemaField> $fields
     */
    public function posted(
        ContentEntityInterface $entity,
        array $form,
        array $fields,
        FormStateInterface $state,
    ): string {
        $input = $state->getUserInput();
        if ([] !== $input) {
            return \is_string($input[self::CONTROL] ?? null) ? $input[self::CONTROL] : '';
        }
        if ($entity->isNew() || $entity->isNewTranslation()) {
            return '';
        }

        return (
            ($entity instanceof EntityChangedInterface ? (string) $entity->getChangedTime() : '')
            . '.'
            . $this->digest($entity, $form, $fields)
        );
    }

    /**
     * Saves a page older than its record from the stored one, when all that was saved meanwhile is in the draft,
     * which the page followed: Drupal compares their stamps alone, and refuses it. It still does any other page;
     * where its form posts no stamp (only a node's does), it would save over the change, and the module refuses.
     *
     * @param array<array-key, mixed>    $form   the stored entity's
     * @param array<string, SchemaField> $fields its fields
     */
    public function resume(
        ContentEntityFormInterface $object,
        FormStateInterface $state,
        ContentEntityInterface $stored,
        array $form,
        array $fields,
    ): void {
        $entity = $object->getEntity();
        // @mago-expect analysis:mixed-assignment a submitted value, checked right below
        $loaded = $state->getUserInput()[self::CONTROL] ?? null;
        if (
            !$entity instanceof ContentEntityInterface
            || !$stored instanceof EntityChangedInterface
            || !\is_string($loaded)
        ) {
            return;
        }
        [$stamp, $digest] = [...explode('.', $loaded, 2), ''];
        $refused = self::older($entity, $state, $stored);
        $unnoticed = !$refused && is_numeric($stamp) && (int) $stamp < (int) $stored->getChangedTime();
        if (!$refused && !$unnoticed) {
            return;
        }
        if (hash_equals($this->digest($stored, $form, $fields), $digest)) {
            $object->setEntity($stored);
            if ($state->hasValue('changed')) {
                $state->setValue('changed', $stored->getChangedTime());
            }
        } elseif ($unnoticed) {
            // The words of Drupal's own, translated with it.
            $state->setErrorByName(
                '',
                new TranslatableMarkup(
                    'The content has either been modified by another user, or you have already submitted modifications. As a result, your changes cannot be saved.',
                ),
            );
        }
    }

    /** Whether the page's entity, or the stamp it posts, is from before the stored one's last save. */
    private static function older(
        ContentEntityInterface $entity,
        FormStateInterface $state,
        ContentEntityInterface&EntityChangedInterface $stored,
    ): bool {
        // @mago-expect analysis:mixed-assignment a submitted value, checked right below
        $posted = $state->getValue('changed');
        if (is_numeric($posted) && (int) $posted < (int) $stored->getChangedTime()) {
            return true;
        }
        foreach ($stored->getTranslationLanguages() as $language) {
            $langcode = $language->getId();
            if (!$entity->hasTranslation($langcode)) {
                continue;
            }
            $opened = $entity->getTranslation($langcode);
            \assert($opened instanceof EntityChangedInterface);
            if ((int) $opened->getChangedTime() < (int) $stored->getTranslation($langcode)->getChangedTime()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed>    $form   the record's form, built from it alone, its items under their keys
     * @param array<string, SchemaField> $fields the fields of that form its draft carries
     */
    private function digest(ContentEntityInterface $entity, array $form, array $fields): string
    {
        $drafted = [];
        foreach ($fields as $key => $field) {
            $name = $field['formName'] ?? '';
            $drafted[$name] = true;
            // A formatted text's key names its format.
            if ($key !== $name) {
                $drafted[TextFormats::within($name) . '[format]'] = true;
            }
        }
        $controls = new LoadedControls();
        $this->controls($form, $drafted, $controls);
        // Publishing is the moderation state's, which the draft carries: the save derives the status from it.
        $moderated = isset($drafted['moderation_state[0][state]']);
        if ($moderated) {
            unset($controls->left['status[value]']);
        }
        // A node's translation metadata is its own status, author and date, which Drupal writes over these controls.
        if ('node' === $entity->getEntityTypeId()) {
            foreach (['status', 'uid', 'created'] as $own) {
                unset($controls->left['content_translation[' . $own . ']']);
            }
        }
        ksort($controls->left);
        $record = [
            $entity->getEntityTypeId(),
            (string) $entity->id(),
            $entity->language()->getId(),
            $controls->left,
            $this->values($entity, '', $controls, $moderated ? ['moderation_state', 'status'] : []),
        ];

        return Crypt::hmacBase64(serialize($record), $this->key->get() . Settings::getHashSalt());
    }

    /**
     * @param array<array-key, mixed> $element
     * @param array<string, true>     $drafted
     */
    private function controls(array $element, array $drafted, LoadedControls $controls): void
    {
        $keyed = true === ($element[ItemKeys::WIDGET] ?? false);
        foreach (Element::children($element) as $key) {
            // @mago-expect analysis:mixed-assignment a render array's element, checked right below
            $child = $element[$key];
            if (!\is_array($child) || \in_array($child['#type'] ?? null, self::VALUELESS, true)) {
                continue;
            }
            // An empty row is the page's own, whose number follows the items'.
            if ($keyed && \is_array($child[ItemKeys::KEY] ?? null) && '' === ($child[ItemKeys::KEY]['#value'] ?? '')) {
                continue;
            }
            $name = \is_string($child['#name'] ?? null) ? $child['#name'] : '';
            if (\in_array($name, self::INTERNAL, true) || ItemKeys::KEY === $key) {
                continue;
            }
            if (ItemKeys::DELTA === $key) {
                $controls->key($name, (int) ($child['#value'] ?? 0));
                continue;
            }
            if (\is_string($key) && str_starts_with($key, '_collaborate_')) {
                continue;
            }
            // Each checkbox is a field of the draft, and the page has none for one its user is not offered.
            $hidden = 'checkboxes' === ($child['#type'] ?? null) ? Choices::hidden($child) : [];
            if ([] !== $hidden) {
                $controls->left[$name] = $hidden;
            }
            if ([] !== array_filter(Element::children($child), static fn(int|string $part): bool => \is_array(
                $child[$part],
            ))) {
                $this->controls($child, $drafted, $controls);
                continue;
            }
            // The order of a keyed item is its collection's.
            if ('' === $name || '_weight' === $key && isset($element[ItemKeys::KEY])) {
                continue;
            }
            $controls->add($name, 'checkbox' === ($child['#type'] ?? null));
            // Checkboxes whose user is offered none have no box: what they hide stays told.
            if ([] === $hidden && !isset($drafted[$name]) && !isset($drafted[$name . '[]'])) {
                $controls->left[$name] = self::plain($child['#value'] ?? null);
            }
        }
    }

    /**
     * The entity's values no control of its form holds, by translation.
     *
     * @param list<string> $derived the fields the draft carries otherwise
     *
     * @return array<string, array<string, mixed>>
     */
    private function values(
        ContentEntityInterface $entity,
        string $prefix,
        LoadedControls $controls,
        array $derived = [],
    ): array {
        $type = $entity->getEntityType();
        $saved = [
            ...$derived,
            ...($type instanceof ContentEntityTypeInterface ? array_values($type->getRevisionMetadataKeys()) : []),
            (string) $type->getKey('revision'),
            'revision_translation_affected',
        ];
        $edited = $entity->language()->getId();
        $values = [];
        foreach ($entity->getTranslationLanguages() as $language) {
            $langcode = $language->getId();
            $translation = $entity->getTranslation($langcode);
            foreach ($translation->getFieldDefinitions() as $name => $definition) {
                $name = (string) $name;
                $shown = $langcode === $edited;
                if (
                    'changed' === $definition->getType()
                    || \in_array($name, $saved, true)
                    // Every translation shares it: the edited one tells it.
                    || !$shown && !$definition->isTranslatable()
                    || $definition->isComputed() && !$shown
                ) {
                    continue;
                }
                $path = '' === $prefix ? $name : $prefix . '[' . $name . ']';
                if ($definition->isComputed() && !$controls->has($path)) {
                    continue;
                }
                $held = $this->items($translation->get($name), $definition, $shown ? $path : null, $controls);
                if ([] !== $held) {
                    $values[$langcode][$name] = $held;
                }
            }
        }

        return $values;
    }

    /**
     * @param string|null $path the field's controls' name; null for a translation the form does not show
     *
     * @return array<int, array<string, mixed>>
     */
    private function items(
        FieldItemListInterface $items,
        FieldDefinitionInterface $definition,
        ?string $path,
        LoadedControls $controls,
    ): array {
        $owned = 'entity_reference_revisions' === $definition->getType();
        $main = $definition->getFieldStorageDefinition()->getMainPropertyName();
        $values = [];
        foreach ($items as $delta => $item) {
            \assert($item instanceof FieldItemInterface);
            foreach ($item->getProperties() as $property => $value) {
                $property = (string) $property;
                // An owned entity's revision follows its own values, below.
                if (
                    $owned && 'target_revision_id' === $property
                    || null !== $path && $controls->holds($path, $property, $property === $main)
                ) {
                    continue;
                }
                $plain = self::plain($value->getValue());
                if ('' !== $plain && [] !== $plain) {
                    $values[$delta][$property] = $plain;
                }
            }
            $subform = null === $path ? null : $controls->subform($path, $delta);
            if (!$owned && null === $subform) {
                continue;
            }
            // @mago-expect analysis:mixed-assignment a computed property, checked right below
            $target = $item->__get('entity');
            if ($target instanceof ContentEntityInterface) {
                $langcode = $items->getEntity()->language()->getId();
                $target = $target->hasTranslation($langcode) ? $target->getTranslation($langcode) : $target;
                $values[$delta]['#entity'] = $this->values($target, $subform ?? '#' . $delta, $controls);
            }
        }

        return $values;
    }

    /** A value as it reads from the database: numbers as text, no value as an empty one. */
    private static function plain(mixed $value): string|array
    {
        return match (true) {
            \is_array($value) => array_map(self::plain(...), $value),
            null === $value || \is_scalar($value) || $value instanceof \Stringable => (string) $value,
            \is_object($value) => $value::class,
            default => '',
        };
    }
}
