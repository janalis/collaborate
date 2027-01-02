<?php

declare(strict_types=1);

namespace Drupal\collaborate_test_access\Hook;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\paragraphs\ParagraphInterface;

/** Withholds the "locked" paragraphs, and those whose text says so, from who may not use the "full" format. */
final class Access
{
    #[Hook('entity_access')]
    public function access(EntityInterface $entity, string $operation, AccountInterface $account): AccessResultInterface
    {
        if (
            'update' !== $operation
            || !$entity instanceof ParagraphInterface
            || $account->hasPermission('use text format full')
        ) {
            return AccessResult::neutral();
        }
        $text = $entity->hasField('field_rich') ? $entity->get('field_rich')->getString() : '';

        return AccessResult::forbiddenIf(
            'locked' === $entity->bundle() || str_contains($text, 'Withheld'),
        )->setCacheMaxAge(0);
    }

    /** The "Kinds" paragraph's kinds are withheld too: a control its form builds, and gives no access to. */
    #[Hook('entity_field_access')]
    public function fieldAccess(
        string $operation,
        FieldDefinitionInterface $definition,
        AccountInterface $account,
        ?FieldItemListInterface $items = null,
    ): AccessResultInterface {
        return AccessResult::forbiddenIf(
            'edit' === $operation
            && 'field_kinds' === $definition->getName()
            && !$account->hasPermission('use text format full')
            && str_contains((string) $items?->getEntity()->get('field_rich')->getString(), 'Kinds'),
        )->setCacheMaxAge(0);
    }

    /**
     * Changes the options of "field_choice", as the state says: an option's key, and whether it is offered.
     *
     * @param array<array-key, mixed> $options
     */
    #[Hook('options_list_alter')]
    public function options(array &$options): void
    {
        /** @var array<string, bool> $offered */
        $offered = \Drupal::state()->get('collaborate_test_access.options', []);
        foreach ($offered as $key => $is) {
            if ($is) {
                $options[$key] = 'Option';
                continue;
            }
            unset($options[$key]);
        }
    }

    /**
     * Takes an option out of the built "field_choice", as the state says: its value stays the control's.
     *
     * @param array<array-key, mixed> $form
     * @param array<string, mixed>    $context
     */
    #[Hook('field_widget_complete_form_alter')]
    public function choice(array &$form, FormStateInterface $state, array $context): void
    {
        /** @var string|null $option */
        $option = \Drupal::state()->get('collaborate_test_access.unoffered');
        $items = ($context['items'] ?? null) instanceof FieldItemListInterface ? $context['items'] : null;
        if (null !== $option && null !== $items && 'field_choice' === $items->getName()) {
            NestedArray::unsetValue($form, ['widget', '#options', $option]);
        }
    }

    /**
     * Has an article's form stay once it saved, as the state says.
     *
     * @param array<array-key, mixed> $form
     */
    #[Hook('form_node_form_alter')]
    public function stays(array &$form): void
    {
        if (true === \Drupal::state()->get('collaborate_test_access.stays')) {
            $parents = ['actions', 'submit', '#submit'];
            /** @var list<mixed> $submit */
            $submit = NestedArray::getValue($form, $parents);
            NestedArray::setValue($form, $parents, [...$submit, [self::class, 'stay']]);
        }
    }

    /** @param array<array-key, mixed> $form */
    public static function stay(array &$form, FormStateInterface $state): void
    {
        $state->setRebuild();
    }

    /**
     * Gives "field_note", or its control alone, a property, as the state says: `{on: 'widget' or 'control', property, value}`.
     *
     * @param array<array-key, mixed> $form
     * @param array<string, mixed>    $context
     */
    #[Hook('field_widget_complete_form_alter')]
    public function note(array &$form, FormStateInterface $state, array $context): void
    {
        /** @var array{on: string, property: string, value: mixed}|null $given */
        $given = \Drupal::state()->get('collaborate_test_access.note');
        $items = ($context['items'] ?? null) instanceof FieldItemListInterface ? $context['items'] : null;
        if (null === $given || null === $items || 'field_note' !== $items->getName()) {
            return;
        }
        NestedArray::setValue(
            $form,
            'control' === $given['on'] ? ['widget', 0, 'value', $given['property']] : ['widget', $given['property']],
            $given['value'],
        );
    }

    /**
     * Withholds a control of the paragraphs whose text says so ("Marked"), or of the new "other" ones, from who may not use the
     * "full" format, as the state says: `{widget: its field, property: '#access' or '#disabled', new: bool}`.
     *
     * @param array<array-key, mixed> $form
     * @param array<string, mixed>    $context
     */
    #[Hook('field_widget_complete_form_alter')]
    public function widget(array &$form, FormStateInterface $state, array $context): void
    {
        /** @var array{widget: string, property: string, new: bool}|null $withheld */
        $withheld = \Drupal::state()->get('collaborate_test_access.withheld');
        $items = ($context['items'] ?? null) instanceof FieldItemListInterface ? $context['items'] : null;
        $widget = \is_array($form['widget'] ?? null) ? $form['widget'] : null;
        if (null === $withheld || null === $items || null === $widget) {
            return;
        }
        $entity = $items->getEntity();
        if (
            !$entity instanceof ParagraphInterface
            || $withheld['widget'] !== $items->getName()
            || $withheld['new'] !== $entity->isNew()
            || !(
                $entity->isNew()
                    ? 'other' === $entity->bundle()
                    : str_contains($entity->get('field_rich')->getString(), 'Marked')
            )
            || \Drupal::currentUser()->hasPermission('use text format full')
        ) {
            return;
        }
        $form['widget'] = [$withheld['property'] => '#disabled' === $withheld['property']] + $widget;
    }
}
