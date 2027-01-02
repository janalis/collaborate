<?php

declare(strict_types=1);

namespace Drupal\collaborate\Bridge;

use Drupal\Core\Field\FieldItemListInterface;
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

    /** The property, and the form's state, holding what an options field does, beside its control. */
    private const string HELD = '#collaborate_held';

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
        // A multiple one may start from '' for no choice, which a browser posts nothing for.
        if ($multiple && [''] === $chosen && !\in_array('', $options, true)) {
            $chosen = [];
        }

        return self::field(
            $multiple ? $name . '[]' : $name,
            $multiple ? array_values(array_diff($chosen, [self::NONE])) : $chosen[0] ?? $options[0] ?? '',
            $options,
        );
    }

    /**
     * @param string|list<string>|null $chosen  not always one of the options: the page tells what it does not show
     * @param list<string>             $options
     *
     * @return array<string, SchemaField>
     */
    private static function field(string $name, string|array|null $chosen, array $options): array
    {
        return [$name => [
            'type' => 'value',
            'initial' => $chosen,
            'formName' => $name,
            'schema' => self::CHOICE_SCHEMA,
            'options' => $options,
        ]];
    }

    /**
     * `hook_field_widget_complete_form_alter`: keeps beside an options field's control what the field holds, as core's
     * widgets leave out of it a choice their user is not offered. A rebuilt form's items are what was sent: one that
     * shows what the form first did holds what it first did.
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
        $place = [self::HELD, self::owner($items, $context), $items->getLangcode(), (string) $items->getName()];
        /** @var array{default: list<string>, held: list<string>}|null $first */
        $first = $state->get($place);
        $first ??= [
            'default' => self::chosen($widget['#default_value'] ?? null),
            'held' => self::held($items, $column),
        ];
        $state->set($place, $first);
        $form['widget'] = [self::HELD => $first] + $widget;
    }

    /** Once the record is saved, a form that stays is built from what it holds since. */
    public static function forget(FormStateInterface $state): void
    {
        $state->set(self::HELD, []);
    }

    /**
     * What tells an entity from the others of a form, wherever its item is moved to; its place where it has neither a
     * UUID, which some types have none of, nor an id yet.
     *
     * @param array<string, mixed> $context
     */
    private static function owner(FieldItemListInterface $items, array $context): string
    {
        $entity = $items->getEntity();
        $form = \is_array($context['form'] ?? null) ? $context['form'] : [];

        return $entity->uuid() ?? json_encode(
            [$entity->getEntityTypeId(), $entity->id() ?? $form['#parents'] ?? []],
            \JSON_THROW_ON_ERROR,
        );
    }

    /**
     * The choices a control's field holds that its user is not offered, which the page does not show; none once another
     * is chosen. Their order tells nothing: a record keeps the one they were saved in, a browser posts its options'.
     *
     * @return list<string>
     */
    public static function hidden(array $control): array
    {
        /** @var array{default: list<string>, held: list<string>}|null $first */
        $first = $control[self::HELD] ?? null;
        if (null === $first) {
            return [];
        }
        $options = self::of($control);
        $shown = static fn(array $choices): array => array_values(array_intersect($options, $choices));
        if ($shown($first['default']) !== $shown(self::chosen($control['#default_value'] ?? null))) {
            return [];
        }
        $hidden = array_values(array_diff($first['held'], $options));
        sort($hidden);

        return $hidden;
    }

    /** What a control starts from, and what its field holds where that hides a choice. */
    public static function told(array $control): mixed
    {
        if ([] === self::hidden($control)) {
            return $control['#default_value'] ?? null;
        }
        /** @var array{default: list<string>, held: list<string>} $first */
        $first = $control[self::HELD];

        return true === ($control['#multiple'] ?? false) ? $first['held'] : $first['held'][0];
    }

    /** @return list<string> the choices a field's items are */
    private static function held(FieldItemListInterface $items, string $column): array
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
