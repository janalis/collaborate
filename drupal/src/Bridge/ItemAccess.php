<?php

declare(strict_types=1);

namespace Drupal\collaborate\Bridge;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\TypedData\DataDefinitionInterface;
use Drupal\filter\Entity\FilterFormat;
use Drupal\filter\FilterFormatInterface;
use Drupal\inline_entity_form\Plugin\Field\FieldWidget\InlineEntityFormSimple;
use Drupal\paragraphs\Plugin\Field\FieldWidget\ParagraphsWidget;

/**
 * Which lists a user's draft holds: a multi-value field is shared whole or not at all, as a draft takes any key for an
 * entry's, and an entry's fields for those of any type of item.
 *
 * What decides is the site's configuration, the entities as stored and the user's access to them, which hold whatever
 * a page submits or a draft holds: the user may use every text format, create every type of entity and edit
 * every field that an item of the list may have, and may edit each item stored. A form that withholds besides, in an
 * item, a control the draft would name, or a list nothing here tells of, closes it too.
 *
 * @phpstan-import-type SchemaField from \Janalis\Collaborate\Draft\DraftJournal
 */
final class ItemAccess
{
    /** The data type of a formatted text's format. */
    private const string FORMAT = 'filter_format';

    /** What an item holds that is no content of it: its buttons, and values the page does not show. */
    private const array NO_CONTENT = ['submit', 'button', 'image_button', 'hidden', 'value', 'token'];

    /**
     * Whether a form gives its user an element, to read and to change, as core tells: it shows all but what FALSE or a
     * result withholds, and takes the input of a control whose access is TRUE alone. Whatever is not empty disables.
     */
    public static function given(array $element): bool
    {
        // @mago-expect analysis:mixed-assignment a render array's value, checked right below
        $access = $element['#access'] ?? true;

        return match (true) {
            $access instanceof AccessResultInterface => $access->isAllowed(),
            true === ($element['#input'] ?? false) => true === $access,
            default => false !== $access,
        } && !($element['#disabled'] ?? false);
    }

    /** Whether a list is its user's whole, whatever its form shows. */
    public static function whole(FieldItemListInterface $items, WidgetInterface $widget): bool
    {
        $stored = self::stored($items);

        // The items of a rebuilt form are what was submitted: they may only close the list.
        return (
            null !== $stored
            && self::takes($items->getFieldDefinition(), $widget)
            && array_all($stored, static fn(FieldItemListInterface $list): bool => self::holds($list, $widget, $widget))
            && self::holds($items, $widget, null)
        );
    }

    /**
     * The controls a form withholds from its user in a list's items, each named below its item; null when the form
     * holds what closes the list: a list of another's, texts of formats not all the user's, a choice the user is not
     * offered, or a list within an item that withholds any control. Of the latter's own items no name is compared, as
     * each page keys them.
     *
     * @param int $depth the segments of the items' names, their key included
     *
     * @return list<string>|null
     */
    public static function withheld(array $element, int $depth, bool $given = true): ?array
    {
        $withheld = [];
        foreach (self::elements($element) as $key => $child) {
            // A removed item has no control; the order is the list's.
            if (true === ($child[ItemKeys::REMOVED] ?? false) || '_weight' === $key) {
                continue;
            }
            // @mago-expect analysis:mixed-assignment a render array's value, checked right below
            $type = $child['#type'] ?? null;
            // An entity's form, or a list, within one: a list's tells whether it is its user's.
            $closed =
                'inline_entity_form' === $type && true !== ($child[ItemKeys::INLINE] ?? false)
                || true === ($child[ItemKeys::WIDGET] ?? false) && true !== ($child[ItemKeys::WHOLE] ?? false)
                || 'text_format' === $type && !self::allowed($child['#allowed_formats'] ?? [])
                || !Choices::offered($child);
            if ('text_format' === $type) {
                // Drupal leaves the choice out when there is but one.
                unset($child['format']);
            }
            $own = $given && self::given($child);
            $below = $closed ? null : self::withheld($child, $depth, $own);
            if (null === $below || [] !== $below && true === ($child[ItemKeys::WIDGET] ?? false)) {
                return null;
            }
            $withheld = [...$withheld, ...$below];
            if (!$own && true === ($child['#input'] ?? false) && !\in_array($type, self::NO_CONTENT, true)) {
                /** @var list<int|string> $parents */
                $parents = $child['#parents'] ?? [];
                $withheld[] = self::below($parents, $depth);
            }
        }

        return $withheld;
    }

    /**
     * Whether a draft would name, in an item added later, a control withheld in one there is: its prototypes match any
     * item's. One that no item gives (a link's text, its field having none) is named by nothing.
     *
     * @param list<string>               $withheld
     * @param array<string, SchemaField> $prototypes
     */
    public static function grants(array $withheld, array $prototypes, int $depth): bool
    {
        return (
            [] !== array_intersect($withheld, array_map(
                static fn(string $key, array $field): string => self::below(
                    ItemKeys::segments($field['formName'] ?? $key),
                    $depth,
                ),
                array_keys($prototypes),
                $prototypes,
            ))
        );
    }

    /** Whether an element has nothing to fill in, whoever it is for: a paragraph that is a divider. */
    public static function blank(array $element): bool
    {
        return array_all(
            self::elements($element),
            static fn(array $child): bool => (
                (true !== ($child['#input'] ?? false) || \in_array($child['#type'] ?? null, self::NO_CONTENT, true))
                && self::blank($child)
            ),
        );
    }

    /** An item's element as a new one's: its texts in the format those start in. */
    public static function started(array $element): array
    {
        foreach (self::elements($element) as $key => $child) {
            $child = self::started($child);
            if ('text_format' === ($child['#type'] ?? null)) {
                /** @var array<string> $allowed */
                $allowed = $child['#allowed_formats'] ?? [];
                $format = self::startingFormat(array_values($allowed));
                $child['#format'] = $format;
                // What the format's select shows, which names the text's fields.
                $child['format'] = ['format' => ['#value' => $format, '#default_value' => $format]];
            }
            $element[$key] = $child;
        }

        return $element;
    }

    /**
     * A control's name below its item, a value of any place alike.
     *
     * @param list<int|string> $segments
     */
    private static function below(array $segments, int $depth): string
    {
        return ItemKeys::name(array_map(
            static fn(int|string $segment): string => ctype_digit((string) $segment) ? '*' : (string) $segment,
            \array_slice($segments, $depth),
        ));
    }

    /**
     * The format a new text starts in: the first the user may use.
     *
     * @param list<string> $allowed each there is when none
     */
    private static function startingFormat(array $allowed): ?string
    {
        $formats = self::enabled();
        uasort(
            $formats,
            static fn(FilterFormatInterface $a, FilterFormatInterface $b): int => (int) FilterFormat::sort($a, $b),
        );

        return array_find_key(
            $formats,
            static fn(FilterFormatInterface $format, string $id): bool => (
                ([] === $allowed || \in_array($id, $allowed, true))
                && $format->access('use')
            ),
        );
    }

    /**
     * The list as stored, in each language, of the revision its form edits; null when it cannot be told.
     *
     * @return list<FieldItemListInterface>|null
     */
    public static function stored(FieldItemListInterface $items): ?array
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
        if ([] !== self::formatted($field) && !self::allowed($field->getSetting('allowed_formats'))) {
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

    /**
     * Whether its user may edit every item there is: each in a format of theirs, a choice they are offered, or an
     * entity of a type it takes.
     *
     * @param WidgetInterface|null $shown the one a form shows the field with, to ask for its options; null for the
     *                                    items of the form itself, whose controls tell theirs
     */
    private static function holds(
        FieldItemListInterface $items,
        ?WidgetInterface $widget,
        ?WidgetInterface $shown,
    ): bool {
        if (!Choices::gives($items, $shown)) {
            return false;
        }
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
            $display = null === $shown ? null : EntityFormDisplay::collectRenderDisplay($entity, self::mode($shown));
            foreach ($entity->getTranslationLanguages() as $language) {
                $translation = $entity->getTranslation($language->getId());
                if (
                    !self::edits($translation, $named)
                    || !array_all(
                        $translation->getFields(false),
                        static fn(FieldItemListInterface $nested): bool => self::holds(
                            $nested,
                            self::nested($widget),
                            self::renderer($display, $nested),
                        ),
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
     * The fields of the site's code, of those forms show, that a new entity of some type gives its user: others (who
     * wrote it, whether it is promoted) are rarely theirs, and no form names them.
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

    /** The form mode of a list's entities: their widget's setting. */
    private static function mode(WidgetInterface $widget): string
    {
        // @mago-expect analysis:mixed-assignment a setting, checked right below
        $mode = $widget->getSetting($widget instanceof InlineEntityFormSimple ? 'form_mode' : 'form_display_mode');

        return \is_string($mode) && '' !== $mode ? $mode : 'default';
    }

    /** The widget that shows a field; none for one its translations share, but in the original. */
    private static function renderer(
        ?EntityFormDisplayInterface $display,
        FieldItemListInterface $items,
    ): ?WidgetInterface {
        $entity = $items->getEntity();
        $translated = $entity instanceof ContentEntityInterface && !$entity->isDefaultTranslation();
        if ($translated && !$items->getFieldDefinition()->isTranslatable()) {
            return null;
        }
        $widget = $display?->getRenderer((string) $items->getName());

        return $widget instanceof WidgetInterface ? $widget : null;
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

    /** @return array<string, FilterFormatInterface> */
    private static function enabled(): array
    {
        /** @var array<string, FilterFormatInterface> */
        return \Drupal::entityTypeManager()->getStorage('filter_format')->loadByProperties(['status' => true]);
    }

    /** Whether its user may use each format a text may take: the enabled ones of those named, or each when none is. */
    private static function allowed(mixed $ids): bool
    {
        $formats = array_map(strval(...), array_keys(self::enabled()));
        $taken = \is_array($ids) && [] !== $ids ? array_values(array_intersect($formats, $ids)) : $formats;

        return [] !== $taken && self::formats($taken);
    }

    /**
     * Whether its user may use each of these formats, none of which is disabled.
     *
     * @param array<array-key, mixed> $ids
     */
    private static function formats(array $ids): bool
    {
        $formats = self::enabled();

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
