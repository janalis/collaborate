<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Kernel;

use Drupal\collaborate\Bridge\Choices;
use Drupal\Core\Form\FormState;
use Drupal\entity_test\Entity\EntityTestNoUuid;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** What an options field holds beside what its control shows. */
#[RunTestsInSeparateProcesses]
final class ChoicesTest extends KernelTestBase
{
    protected static $modules = ['system', 'user', 'field', 'text', 'options', 'entity_test', 'collaborate'];

    protected function setUp(): void
    {
        parent::setUp();
        FieldStorageConfig::create([
            'field_name' => 'field_choices',
            'entity_type' => 'entity_test_no_uuid',
            'type' => 'list_string',
            'cardinality' => -1,
            'settings' => ['allowed_values' => ['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D']],
        ])->save();
        FieldConfig::create([
            'field_name' => 'field_choices',
            'entity_type' => 'entity_test_no_uuid',
            'bundle' => 'entity_test_no_uuid',
        ])->save();
    }

    /** Not every type of entity has a UUID: two in one form, saved or not, are told apart all the same. */
    public function testEntitiesWithoutAUuidHoldTheirOwnChoices(): void
    {
        $state = new FormState();
        $told = fn(?int $id, int $delta, string $choice): mixed => Choices::told($this->control(
            $state,
            $id,
            $delta,
            [$choice],
        ));
        self::assertSame(['b'], $told(1, 0, 'b'));
        self::assertSame(['c'], $told(2, 1, 'c'));
        self::assertSame(['d'], $told(null, 2, 'd'));
        self::assertSame(['b'], $told(null, 3, 'b'));
        // Built again, in another order: each has what it first held.
        self::assertSame(['c'], $told(2, 0, 'd'));
        self::assertSame(['d'], $told(null, 2, 'b'));
    }

    /** The record keeps its choices in the order they were saved in, a browser posts them in its options'. */
    public function testTheOrderOfChoicesIsNone(): void
    {
        $state = new FormState();
        self::assertSame(['c', 'd'], Choices::hidden($this->control($state, 1, 0, ['d', 'b', 'c', 'a'], ['b', 'a'])));
        self::assertSame(['c', 'd'], Choices::hidden($this->control($state, 1, 0, ['a', 'b'], ['a', 'b'])));
        self::assertSame([], Choices::hidden($this->control($state, 1, 0, ['a'], ['a'])));
    }

    /**
     * The multiple select of an entity's choices, "a" and "b" offered when it starts from some, "a" alone otherwise.
     *
     * @param list<string> $choices
     * @param list<string> $default
     *
     * @return array<array-key, mixed>
     */
    private function control(FormState $state, ?int $id, int $delta, array $choices, array $default = []): array
    {
        $entity = EntityTestNoUuid::create(['id' => $id, 'field_choices' => $choices]);
        self::assertNull($entity->uuid());
        $form = ['widget' => [
            '#key_column' => 'value',
            '#multiple' => true,
            '#options' => [] === $default ? ['a' => 'A'] : ['a' => 'A', 'b' => 'B'],
            '#default_value' => $default,
        ]];
        Choices::keep($form, $state, [
            'items' => $entity->get('field_choices'),
            'form' => ['#parents' => ['items', $delta]],
        ]);

        self::assertIsArray($form['widget']);

        return $form['widget'];
    }
}
