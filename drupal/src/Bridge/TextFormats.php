<?php

declare(strict_types=1);

namespace Drupal\collaborate\Bridge;

use Drupal\Core\Render\Element;
use Drupal\editor\EditorInterface;

/**
 * The format a formatted text shows, its editor, and the texts a page keeps to itself since it chose another.
 *
 * @phpstan-import-type SchemaField from \Janalis\Collaborate\Draft\DraftJournal
 */
final class TextFormats
{
    /**
     * The format a formatted text shows (chosen anew in a rebuilt form) when it is one the field offers, else its own.
     */
    public static function shown(array $element): ?string
    {
        // @mago-expect analysis:mixed-assignment a render array's element, checked right below
        $select = $element['format']['format'] ?? [];
        // @mago-expect analysis:mixed-assignment a submitted value, checked right below
        $shown = \is_array($select) ? $select['#value'] ?? null : null;
        // @mago-expect analysis:mixed-assignment a render array's value, checked right below
        $format = \is_string($shown) && \is_array($select['#options'] ?? null) && isset($select['#options'][$shown])
            ? $shown
            : $element['format']['format']['#default_value'] ?? $element['#format'] ?? null;

        return \is_string($format) && '' !== $format ? $format : null;
    }

    /** The editor a format is edited with (`ckeditor5`), or null for a plain textarea. */
    public static function editor(string $format): ?string
    {
        $entities = \Drupal::entityTypeManager();
        // A site without the Editor module edits every format in a plain textarea.
        if (!$entities->hasDefinition('editor')) {
            return null;
        }
        $editor = $entities->getStorage('editor')->load($format);

        return $editor instanceof EditorInterface ? $editor->getEditor() : null;
    }

    /**
     * The record's fields but the texts its page submits in another format than the record's: one the page removed
     * with its item is still the draft's.
     *
     * @param array<string, SchemaField> $fields    the record's
     * @param array<string, SchemaField> $submitted the submitted form's
     * @param array<string, true>        $texts     the names of the submitted form's texts
     *
     * @return array<string, SchemaField>
     */
    public static function followed(array $fields, array $submitted, array $texts): array
    {
        return array_filter(
            $fields,
            // A formatted text's key is its format's, then its control's name.
            static fn(array $field, string $key): bool => (
                $key === ($field['formName'] ?? $key)
                || isset($submitted[$key])
                || !isset($texts[self::within($field['formName'] ?? $key)])
            ),
            \ARRAY_FILTER_USE_BOTH,
        );
    }

    /** The name a formatted text's controls are below. */
    public static function text(array $element): string
    {
        $value = \is_array($element['value'] ?? null) ? $element['value'] : [];
        $name = ItemAccess::name($value) ?? '';

        return self::within($name);
    }

    /** The name of the text a control is of. */
    public static function within(string $name): string
    {
        return substr($name, 0, (int) strrpos($name, '['));
    }

    /** @return array<string, true> the names of a form's formatted texts */
    public static function names(array $element): array
    {
        $names = 'text_format' === ($element['#type'] ?? null) ? [self::text($element) => true] : [];
        // @mago-expect analysis:mixed-assignment a render array's element, checked right below
        foreach ($element as $key => $child) {
            $names += \is_array($child) && Element::child((string) $key) ? self::names($child) : [];
        }

        return $names;
    }

    /**
     * Tells the page's script the texts it keeps: one in a list would else be taken for an item added in its format.
     *
     * @param array<string, bool> $shared by the name its controls are below, whether a list or text is shared
     */
    public static function mark(array &$element, array $shared): void
    {
        $value = \is_array($element['value'] ?? null) ? $element['value'] : [];
        if ('text_format' === ($element['#type'] ?? null) && false === ($shared[self::text($element)] ?? null)) {
            $attributes = \is_array($value['#attributes'] ?? null) ? $value['#attributes'] : [];
            $element['value'] = ['#attributes' => ['data-collaborate-kept' => ''] + $attributes] + $value;
        }
        // @mago-expect analysis:mixed-assignment a render array's element, checked right below
        foreach ($element as $key => $child) {
            if (!\is_array($child) || !Element::child((string) $key)) {
                continue;
            }
            self::mark($child, $shared);
            $element[$key] = $child;
        }
    }

    /**
     * The fields but those of the texts the page keeps, their format chosen in it: a rebuild ("Add another item")
     * takes what was submitted for the record's.
     *
     * @param array<string, SchemaField> $fields
     * @param array<string, bool>        $shared by the name its controls are below, whether a list or text is shared
     *
     * @return array<string, SchemaField>
     */
    public static function unkept(array $fields, array $shared): array
    {
        $kept = array_keys(array_filter($shared, static fn(bool $is): bool => !$is));

        return array_filter(
            $fields,
            static fn(
                array $field,
                string $name,
            ): bool => !array_any($kept, static fn(string $text): bool => str_starts_with(
                $field['formName'] ?? $name,
                $text . '[',
            )),
            \ARRAY_FILTER_USE_BOTH,
        );
    }
}
