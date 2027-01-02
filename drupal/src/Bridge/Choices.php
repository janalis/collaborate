<?php

declare(strict_types=1);

namespace Drupal\collaborate\Bridge;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\Plugin\Field\FieldWidget\OptionsWidgetBase;
use Drupal\Core\Field\WidgetInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\OptGroup;
use Janalis\Collaborate\Draft\FieldNames;

/**
 * The options a draft's selects and radios offer their user, signed in the page's grant: the draft takes no other.
 *
 * @phpstan-import-type SchemaField from \Janalis\Collaborate\Draft\DraftJournal
 */
final class Choices
{
    /** A select's or radios' choice, as its control tells it: a clean draft kept from before takes the record's. */
    private const string CHOICE_SCHEMA = 'drupal-choice:1';

    /** The option core's widgets add for no choice. */
    private const string NONE = '_none';

    /** The controls that offer choices. */
    private const array TYPES = ['select', 'radios', 'checkboxes', 'language_select'];

    /** The property holding what an options field stores, beside its control. */
    private const string STORED = '#collaborate_stored';

    /** The bytes a grant holds of its controls' options, of the 2 MiB a request may have. */
    private const int MAX_OPTIONS = 262_144;

    /**
     * What a control offers its user, which the draft takes nothing else for: a workflow's transitions, say, are
     * those of who chooses.
     *
     * @return list<string>
     */
    public static function of(array $control): array
    {
        $options = \is_array($control['#options'] ?? null) ? $control['#options'] : [];

        return array_map(strval(...), array_keys(OptGroup::flattenOptions($options)));
    }

    /**
     * Radios' choice, none when no one is chosen.
     *
     * @return array<string, SchemaField>
     */
    public static function radios(array $control, string $name, mixed $value): array
    {
        $chosen = \is_scalar($value) && !\in_array((string) $value, ['', self::NONE], true) ? (string) $value : null;

        return self::field($name, $chosen, self::of($control));
    }

    /**
     * A select's choice as its control tells it, whatever the form's default is made of: option keys, as text; the
     * first option when a single one has none, as browsers show it.
     *
     * @return array<string, SchemaField>
     */
    public static function select(array $control, string $name, mixed $value): array
    {
        $chosen = array_map(
            strval(...),
            array_values(array_filter(\is_array($value) ? $value : [$value], \is_scalar(...))),
        );
        $multiple = true === ($control['#multiple'] ?? false);
        $options = self::of($control);
        if ([''] === $chosen && !\in_array('', $options, true)) {
            $chosen = [];
        }

        return self::field(
            $multiple ? $name . '[]' : $name,
            $multiple ? array_values(array_diff($chosen, [self::NONE])) : $chosen[0] ?? $options[0] ?? '',
            $options,
        );
    }

    /**
     * None for a control that holds a value it does not offer: its user's page would show another.
     *
     * @param string|list<string>|null $chosen
     * @param list<string>             $options
     *
     * @return array<string, SchemaField>
     */
    private static function field(string $name, string|array|null $chosen, array $options): array
    {
        return (
            [] === array_diff(\is_array($chosen) ? $chosen : [$chosen ?? $options[0] ?? ''], $options)
                ? [$name => [
                    'type' => 'value',
                    'initial' => $chosen,
                    'formName' => $name,
                    'schema' => self::CHOICE_SCHEMA,
                    'options' => $options,
                ]]
                : []
        );
    }

    /**
     * `hook_field_widget_complete_form_alter`: keeps beside an options field's control what the field stores. Core's
     * widgets leave out of it a choice their user is not offered, and a rebuilt form's items are what was sent.
     *
     * @param array<array-key, mixed> $form
     * @param array<string, mixed>    $context
     */
    public static function keep(array &$form, FormStateInterface $state, array $context): void
    {
        $items = ($context['items'] ?? null) instanceof FieldItemListInterface ? $context['items'] : null;
        $widget = \is_array($form['widget'] ?? null) ? $form['widget'] : [];
        $column = \is_string($widget['#key_column'] ?? null) ? $widget['#key_column'] : null;
        if (null === $items || null === $column) {
            return;
        }
        $stored = $state->isRebuilding()
            ? array_find(
                ItemAccess::stored($items) ?? [],
                static fn(FieldItemListInterface $list): bool => $list->getLangcode() === $items->getLangcode(),
            )
            : $items;
        $form['widget'] = [self::STORED => null === $stored ? [] : self::stored($stored, $column)] + $widget;
    }

    /** Whether a control offers the choices it starts with, and those its field stores. */
    public static function offered(array $control): bool
    {
        $type = \is_string($control['#type'] ?? null) ? $control['#type'] : null;
        // Without the Language module, core neither fills a language's select in nor shows it.
        if (!\in_array($type, self::TYPES, true) || !isset($control['#options'])) {
            return true;
        }
        // @mago-expect analysis:mixed-assignment a render array's value, which chosen() checks
        $shown = $control['#default_value'] ?? null;
        if ('checkboxes' === $type && \is_array($shown)) {
            // One not checked may be given as 0.
            $shown = array_filter($shown, static fn(mixed $value): bool => 0 !== $value);
        }

        return (
            [] === array_diff([
                ...self::chosen($shown),
                ...self::chosen($control[self::STORED] ?? null),
            ], self::of($control))
        );
    }

    /**
     * Whether an options widget offers its user all that a field stores: asked as the widget asks, whose own answer
     * is for the entity it asked of first.
     */
    public static function gives(FieldItemListInterface $items, ?WidgetInterface $widget): bool
    {
        if (!$widget instanceof OptionsWidgetBase || $items->isEmpty()) {
            return true;
        }
        $field = $items->getFieldDefinition();
        $storage = $field->getFieldStorageDefinition();
        $column = $storage->getPropertyNames()[0] ?? '';
        $entity = $items->getEntity();
        $options = $storage->getOptionsProvider($column, $entity)?->getSettableOptions(\Drupal::currentUser());
        if (null === $options) {
            return true;
        }
        $context = ['fieldDefinition' => $field, 'entity' => $entity, 'widget' => $widget];
        \Drupal::moduleHandler()->alter('options_list', $options, $context);

        return [] === array_diff(self::stored($items, $column), self::of(['#options' => $options]));
    }

    /** @return list<string> the choices a field stores */
    private static function stored(FieldItemListInterface $items, string $column): array
    {
        $values = [];
        foreach ($items as $item) {
            $values[] = $item->get($column)->getValue();
        }

        return self::chosen($values);
    }

    /** @return list<string> the choices of a value, no choice being none */
    private static function chosen(mixed $value): array
    {
        $values = array_filter(\is_array($value) ? $value : [$value], \is_scalar(...));

        return array_values(array_diff(array_map(strval(...), $values), ['', self::NONE]));
    }

    /**
     * Adds a kind of item's fields to those of others: a control two kinds have offers the options of each, as what
     * tells a new item's kind is its key. Its form refuses another kind's.
     *
     * @param array<string, SchemaField> $fields
     * @param array<string, SchemaField> $others
     *
     * @return array<string, SchemaField>
     */
    public static function merged(array $fields, array $others): array
    {
        foreach ($others as $name => $field) {
            if (!isset($fields[$name]['options'], $field['options'])) {
                continue;
            }
            $fields[$name]['options'] = array_values(array_unique([
                ...$fields[$name]['options'],
                ...$field['options'],
            ]));
        }

        return $fields + $others;
    }

    /**
     * Leaves out of a draft the selects whose options its grant, which each request carries, has no room for: a list
     * goes whole, as an item whose select were missing would be saved with another choice.
     *
     * @param array<string, SchemaField> $fields
     *
     * @return array<string, SchemaField>
     */
    public static function bounded(array $fields): array
    {
        $lists = array_filter(array_map(FieldNames::collectionPath(...), array_keys($fields)), is_string(...));
        $units = [];
        foreach ($fields as $name => $field) {
            $control = $field['formName'] ?? $name;
            // The outermost list it is in, or the field alone.
            $within = array_filter($lists, static fn(string $list): bool => str_starts_with($control, $list . '['));
            usort($within, static fn(string $a, string $b): int => \strlen($a) <=> \strlen($b));
            $units[$within[0] ?? $name][$name] = \strlen(json_encode($field['options'] ?? [], \JSON_THROW_ON_ERROR));
        }
        $size = 0;
        foreach ($units as $unit) {
            $length = array_sum($unit);
            if (($size + $length) > self::MAX_OPTIONS) {
                $fields = array_diff_key($fields, $unit);
                continue;
            }
            $size += $length;
        }

        return $fields;
    }
}
