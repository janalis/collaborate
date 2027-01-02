<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Form;

use Janalis\Collaborate\Draft\DraftJournal;
use Janalis\Collaborate\Draft\FieldNames;
use Symfony\Component\Form\ChoiceList\View\ChoiceGroupView;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;

/**
 * The choices a page offers its user, which its grant signs: the draft takes no other for them, as their form would
 * refuse it. They are read from the page's view, so that nothing is loaded that the page does not show.
 *
 * A field whose page holds a part of its choices alone (an autocomplete, `choice_lazy`) takes any value, and so does
 * one whose choices the page's own script changes, which its form tells ({@see OPEN}).
 *
 * @phpstan-import-type SchemaField from DraftJournal
 *
 * @internal
 */
final class OfferedChoices
{
    /** The form option of a field whose page may hold other choices than those its form was built with. */
    public const string OPEN = 'collaborate_open_choices';

    /** The block prefix of EasyAdmin's autocomplete, around the field that lists what is chosen. */
    private const string EASYADMIN_AUTOCOMPLETE = 'ea_autocomplete';

    /** What a field's options take beside them: their name, and what separates them. */
    private const int OVERHEAD = 12;

    /**
     * Names the options of each field of the page's form, the shortest lists first, as far as `$room` goes: a field
     * left without takes any value.
     *
     * @param array<string, SchemaField> $fields
     * @param int                        $room   in bytes of the grant's JSON
     *
     * @return array<string, SchemaField>
     */
    public static function sign(array $fields, FormInterface $form, FormView $view, int $room): array
    {
        $offered = self::of($form, $view, $form->getName());
        $options = [];
        foreach ($fields as $name => $field) {
            if (isset($offered[$field['formName'] ?? $name])) {
                $options[$name] = $offered[$field['formName'] ?? $name];
            }
        }
        $sizes = array_map(
            static fn(array $values): int => \strlen(json_encode($values, \JSON_THROW_ON_ERROR)) + self::OVERHEAD,
            $options,
        );
        asort($sizes);
        foreach ($sizes as $name => $size) {
            $room -= $size;
            if ($room >= 0) {
                $fields[$name]['options'] = $options[$name];
            }
        }

        return $fields;
    }

    /** @return array<string, list<string>> the choices of each field below a form, by the name its control posts under */
    private static function of(FormInterface $form, FormView $view, string $path): array
    {
        $offered = [];
        foreach ($form as $name => $child) {
            if (isset($view->children[$name])) {
                $offered += self::field($form, $child, $view->children[$name], $path . '[' . $name . ']');
            }
        }
        // @mago-expect analysis:mixed-assignment an attribute holds anything: the condition narrows it
        $prototype = $form->getConfig()->getAttribute('prototype');
        // @mago-expect analysis:mixed-assignment a view's variable is mixed: the condition narrows it
        $shown = $view->vars['prototype'] ?? null;
        if ($prototype instanceof FormInterface && $shown instanceof FormView) {
            $offered += self::field($form, $prototype, $shown, FieldNames::entryPrototype($path));
        }

        return $offered;
    }

    /** @return array<string, list<string>> */
    private static function field(FormInterface $parent, FormInterface $form, FormView $view, string $path): array
    {
        // @mago-expect analysis:mixed-assignment a view's variable is mixed: the condition narrows it
        $choices = $view->vars['choices'] ?? null;
        $config = $form->getConfig();
        if (!$config->hasAttribute('choice_list') || !\is_array($choices)) {
            return self::of($form, $view, $path);
        }
        if (self::open($parent, $form)) {
            return [];
        }
        $multiple = true === $config->getOption('multiple');
        /** @var array<array-key, ChoiceView|ChoiceGroupView> $preferred */
        $preferred = $view->vars['preferred_choices'] ?? [];

        /** @var array<array-key, ChoiceView|ChoiceGroupView> $choices */
        return [
            // No choice is one too, where there may be one alone.
            $path . ($multiple ? '[]' : '') => array_values(array_unique([
                ...($multiple ? [] : ['']),
                ...self::values($preferred),
                ...self::values($choices),
            ])),
        ];
    }

    /** Whether the page may hold, of a field's choices, others than those its view lists. */
    private static function open(FormInterface $parent, FormInterface $form): bool
    {
        $config = $form->getConfig();

        return (
            true === $config->getOption(self::OPEN)
            || true === $config->getOption('choice_lazy')
            // Symfony UX's autocomplete, when it asks the server for the choices: its entity types set an attribute.
            || null !== $config->getOption('autocomplete_url')
            || $config->hasAttribute('autocomplete_url')
            || self::EASYADMIN_AUTOCOMPLETE === $parent->getConfig()->getType()->getBlockPrefix()
        );
    }

    /**
     * @param iterable<ChoiceView|ChoiceGroupView> $choices
     *
     * @return iterable<int, string>
     */
    private static function values(iterable $choices): iterable
    {
        foreach ($choices as $choice) {
            if ($choice instanceof ChoiceGroupView) {
                yield from self::values($choice);
                continue;
            }
            yield $choice->value;
        }
    }
}
