<?php

declare(strict_types=1);

namespace Drupal\collaborate\Bridge;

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
     * The record's fields but the texts its page submits in another format than the record's.
     *
     * @param array<string, SchemaField> $fields    the record's
     * @param array<string, SchemaField> $submitted the submitted form's
     *
     * @return array<string, SchemaField>
     */
    public static function followed(array $fields, array $submitted): array
    {
        return array_filter(
            $fields,
            // A formatted text's key is its format's, then its control's name.
            static fn(array $field, string $key): bool => (
                $key === ($field['formName'] ?? $key)
                || isset($submitted[$key])
            ),
            \ARRAY_FILTER_USE_BOTH,
        );
    }

    /** The name a formatted text's controls are below. */
    public static function text(array $element): string
    {
        $value = \is_array($element['value'] ?? null) ? $element['value'] : [];
        $name = ItemAccess::name($value) ?? '';

        return substr($name, 0, (int) strrpos($name, '['));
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
