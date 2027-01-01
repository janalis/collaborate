<?php

declare(strict_types=1);

namespace Drupal\collaborate\Bridge;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\TypedData\DataDefinitionInterface;
use Drupal\filter\FilterFormatInterface;
use Drupal\inline_entity_form\Plugin\Field\FieldWidget\InlineEntityFormSimple;
use Drupal\paragraphs\Plugin\Field\FieldWidget\ParagraphsWidget;
use Janalis\Collaborate\Draft\FieldDefinitions;
use Janalis\Collaborate\Draft\FieldNames;

/**
 * Which lists a user's draft holds: a multi-value field is shared whole or not at all, as a draft takes any key for an
 * entry's, and an entry's fields for those of any type of item.
 *
 * What decides is the site's configuration, the entities as stored and the user's access to them, which hold whatever
 * a page submits or a draft holds: the user may use every text format, create every type of entity and edit
 * every field that an item of the list may have, and may edit each item stored. A form that withholds a control of the list
 * besides, or a list nothing here tells of, closes it too.
 */
final class ItemAccess
{
    /** The data type of a formatted text's format. */
    private const string FORMAT = 'filter_format';

    /** What an item holds that is no content of it: its buttons, and values the page does not show. */
    private const array NO_CONTENT = ['submit', 'button', 'image_button', 'hidden', 'value', 'token'];

    /** Whether a form gives its user an element, to read and to change. */
    public static function given(array $element): bool
    {
        // @mago-expect analysis:mixed-assignment a render array's value, checked right below
        $access = $element['#access'] ?? true;

        return (
            (true === $access || $access instanceof AccessResultInterface && $access->isAllowed())
            && false === ($element['#disabled'] ?? false)
        );
    }

    /** Whether a list is its user's whole, whatever its form shows. */
    public static function whole(FieldItemListInterface $items, WidgetInterface $widget): bool
    {
        $stored = self::stored($items);

        // The items of a rebuilt form are what was submitted: they may only close the list.
        return (
            null !== $stored
            && self::takes($items->getFieldDefinition(), $widget)
            && array_all([...$stored, $items], static fn(FieldItemListInterface $list): bool => self::holds(
                $list,
                $widget,
            ))
        );
    }

    /**
     * Whether a form withholds from its user a control it shows of a list.
     *
     * A field the forms of all its inline entities leave out (who wrote a page, its language on a site of one) closes
     * nothing: the draft names it for none.
     */
    public static function withholds(array $list): bool
    {
        $hidden = [];
        foreach (self::elements($list) as $item) {
            $form = \is_array($item['inline_entity_form'] ?? null) ? $item['inline_entity_form'] : [];
            if ([] === $form) {
                continue;
            }
            $hidden[] = array_keys(array_filter(
                self::elements($form),
                static fn(array $field): bool => !self::given($field),
            ));
        }

        /** @var list<array-key> $everywhere */
        $everywhere = [] === $hidden ? [] : array_values(array_intersect(...$hidden));

        return self::closes($list, true, $everywhere);
    }

    /**
     * @param bool            $given  whether what holds the element is the user's
     * @param list<array-key> $hidden the fields every inline entity's form leaves out
     */
    private static function closes(array $element, bool $given, array $hidden, bool $form = false): bool
    {
        foreach (self::elements($element) as $key => $child) {
            // A removed item has no control; the order is the list's.
            if (
                true === ($child[ItemKeys::REMOVED] ?? false)
                || '_weight' === $key
                || $form && \in_array($key, $hidden, true)
            ) {
                continue;
            }
            // @mago-expect analysis:mixed-assignment a render array's value, checked right below
            $type = $child['#type'] ?? null;
            // An entity's form, or a list, within one: a list's tells whether it is its user's.
            if ('inline_entity_form' === $type && true !== ($child[ItemKeys::INLINE] ?? false)) {
                return true;
            }
            if (true === ($child[ItemKeys::WIDGET] ?? false) && true !== ($child[ItemKeys::WHOLE] ?? false)) {
                return true;
            }
            if ('text_format' === $type) {
                // Drupal leaves the choice out when there is but one.
                unset($child['format']);
                if (!self::formats($child['#allowed_formats'] ?? [])) {
                    return true;
                }
            }
            $own = $given && self::given($child);
            if (!$own && true === ($child['#input'] ?? false) && !\in_array($type, self::NO_CONTENT, true)) {
                return true;
            }
            if (self::closes($child, $own, $hidden, 'inline_entity_form' === $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The list as stored, in each language, of the revision its form edits; null when it cannot be told.
     *
     * @return list<FieldItemListInterface>|null
     */
    private static function stored(FieldItemListInterface $items): ?array
    {
        $host = $items->getEntity();
        if (!$host instanceof ContentEntityInterface) {
            return null;
        }
        if ($host->isNew()) {
            return [];
        }
        $storage = \Drupal::entityTypeManager()->getStorage($host->getEntityTypeId());
        $stored = $storage instanceof RevisionableStorageInterface && $host->getEntityType()->isRevisionable()
            ? $storage->loadRevision($host->getLoadedRevisionId())
            : $storage->loadUnchanged($host->id() ?? '');
        if (!$stored instanceof ContentEntityInterface) {
            return null;
        }

        return array_map(static fn(LanguageInterface $language): FieldItemListInterface => $stored->getTranslation(
            $language->getId(),
        )->get((string) $items->getName()), array_values($stored->getTranslationLanguages()));
    }

    /**
     * Whether its user may give a field all that it takes.
     *
     * @param list<string> $within the paragraph types the field is within: one within itself has no end
     */
    private static function takes(FieldDefinitionInterface $field, ?WidgetInterface $widget, array $within = []): bool
    {
        if ([] !== self::formatted($field) && !self::formats($field->getSetting('allowed_formats'))) {
            return false;
        }
        $bundles = self::bundles($field, $widget);
        if (null === $bundles) {
            return true;
        }
        $blanks = self::blanks($field, $bundles);
        if ([] === $blanks || [] !== array_intersect($bundles, $within)) {
            return false;
        }
        $named = self::named($blanks);
        foreach ($blanks as $bundle => $blank) {
            if (!self::edits($blank, $named)) {
                return false;
            }
            foreach ($blank->getFieldDefinitions() as $nested) {
                if (
                    $nested instanceof FieldConfigInterface
                    && !self::takes($nested, self::nested($widget), [...$within, $bundle])
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Whether its user may edit every item there is: each in a format of theirs, or an entity of a type it takes. */
    private static function holds(FieldItemListInterface $items, ?WidgetInterface $widget): bool
    {
        $field = $items->getFieldDefinition();
        $formatted = self::formatted($field);
        $bundles = self::bundles($field, $widget);
        $named = null;
        foreach ($items as $item) {
            if ($item->isEmpty()) {
                continue;
            }
            $used = array_map(static fn(string $name): mixed => $item->get($name)->getValue(), $formatted);
            if ([] !== $used && !self::formats($used)) {
                return false;
            }
            if (null === $bundles) {
                continue;
            }
            // @mago-expect analysis:mixed-assignment a property's value, checked right below
            $entity = $item->get('entity')->getValue();
            if (!$entity instanceof ContentEntityInterface || !\in_array($entity->bundle(), $bundles, true)) {
                return false;
            }
            $named ??= self::named(self::blanks($field, $bundles));
            foreach ($entity->getTranslationLanguages() as $language) {
                $translation = $entity->getTranslation($language->getId());
                if (
                    !self::edits($translation, $named)
                    || !array_all(
                        $translation->getFields(false),
                        static fn(FieldItemListInterface $nested): bool => self::holds($nested, self::nested($widget)),
                    )
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether its user may edit an entity, and each of its fields.
     *
     * @param list<string> $named the fields every entity type has that the list's forms give
     */
    private static function edits(ContentEntityInterface $entity, array $named): bool
    {
        return (
            $entity->access('update')
            && array_all(
                $entity->getFields(false),
                static fn(FieldItemListInterface $items): bool => (
                    !$items->getFieldDefinition() instanceof FieldConfigInterface
                    && !\in_array($items->getName(), $named, true)
                    || $items->access('edit')
                ),
            )
        );
    }

    /**
     * A new entity of each type a list takes; none when its user may not create one of them.
     *
     * @param list<string> $bundles
     *
     * @return array<string, ContentEntityInterface>
     */
    private static function blanks(FieldDefinitionInterface $field, array $bundles): array
    {
        $entities = \Drupal::entityTypeManager();
        $type = (string) $field->getSetting('target_type');
        $key = (string) $entities->getDefinition($type)?->getKey('bundle');
        $blanks = [];
        foreach ($bundles as $bundle) {
            $blank = $entities->getStorage($type)->create('' === $key ? [] : [$key => $bundle]);
            if (
                !$blank instanceof ContentEntityInterface
                || !$entities->getAccessControlHandler($type)->createAccess($bundle)
            ) {
                return [];
            }
            $blanks[$bundle] = $blank;
        }

        return $blanks;
    }

    /**
     * The fields of the site's code, of those forms show, that a new entity of some type gives its user: others (who wrote it, whether it is
     * promoted) are rarely theirs, and no form names them.
     *
     * @param array<string, ContentEntityInterface> $blanks
     *
     * @return list<string>
     */
    private static function named(array $blanks): array
    {
        $named = [];
        foreach ($blanks as $blank) {
            foreach ($blank->getFields(false) as $name => $items) {
                $field = $items->getFieldDefinition();
                // An id, say, is a new entity's to set, and no form's.
                $shown = $field->isDisplayConfigurable('form') || null !== $field->getDisplayOptions('form');
                if (!$shown || !$items->access('edit')) {
                    continue;
                }
                $named[] = (string) $name;
            }
        }

        return array_values(array_unique($named));
    }

    /**
     * The types of the entities whose forms a field's items are; null when they are none. None for a widget of which
     * nothing here tells.
     *
     * @return list<string>|null
     */
    private static function bundles(FieldDefinitionInterface $field, ?WidgetInterface $widget): ?array
    {
        $revisions = 'entity_reference_revisions' === $field->getType();
        if ($revisions && $widget instanceof ParagraphsWidget) {
            return array_map(strval(...), array_keys($widget->getAllowedTypes($field)));
        }
        if ($revisions || !$widget instanceof InlineEntityFormSimple) {
            return $revisions ? [] : null;
        }
        $known = \Drupal::service('entity_type.bundle.info');
        \assert($known instanceof EntityTypeBundleInfoInterface);
        $bundles = array_keys($known->getBundleInfo((string) $field->getSetting('target_type')));
        // @mago-expect analysis:mixed-assignment a setting, checked right below
        $settings = $field->getSetting('handler_settings');
        // @mago-expect analysis:mixed-assignment a setting, checked right below
        $taken = \is_array($settings) ? $settings['target_bundles'] ?? null : null;

        return array_values(array_map(
            strval(...),
            \is_array($taken) && [] !== $taken ? array_intersect($bundles, $taken) : $bundles,
        ));
    }

    /** The widget a list's entities may have for their own paragraphs; their other lists' forms tell of themselves. */
    private static function nested(?WidgetInterface $widget): ?ParagraphsWidget
    {
        return $widget instanceof ParagraphsWidget ? $widget : null;
    }

    /** @return list<string> the properties of a field's items that hold a text format */
    private static function formatted(FieldDefinitionInterface $field): array
    {
        $properties = array_filter(
            $field->getFieldStorageDefinition()->getPropertyDefinitions(),
            static fn(DataDefinitionInterface $property): bool => self::FORMAT === $property->getDataType(),
        );

        return array_map(strval(...), array_keys($properties));
    }

    /** Whether its user may use each of these formats, or each there is when none is named. */
    private static function formats(mixed $ids): bool
    {
        /** @var array<string, FilterFormatInterface> $formats */
        $formats = \Drupal::entityTypeManager()->getStorage('filter_format')->loadByProperties(['status' => true]);
        $ids = \is_array($ids) && [] !== $ids ? $ids : array_keys($formats);

        return array_all(
            $ids,
            static fn(mixed $id): bool => (
                (\is_string($id) || \is_int($id))
                && isset($formats[$id])
                && $formats[$id]->access('use')
            ),
        );
    }

    /** The name a control posts under: a multiple select's holds a list. */
    public static function name(array $control): ?string
    {
        $name = \is_string($control['#name'] ?? null) ? $control['#name'] : null;
        $list = 'select' === ($control['#type'] ?? null) && true === ($control['#multiple'] ?? false);

        return null !== $name && $list && !str_ends_with($name, '[]') ? $name . '[]' : $name;
    }

    /** @return array<array-key, array<array-key, mixed>> */
    private static function elements(array $element): array
    {
        /** @var array<array-key, array<array-key, mixed>> */
        return array_filter(
            $element,
            static fn(mixed $child, string|int $key): bool => \is_array($child) && Element::child((string) $key),
            \ARRAY_FILTER_USE_BOTH,
        );
    }
}
