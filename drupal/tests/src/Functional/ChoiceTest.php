<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Selects, radios, checkboxes and numbers: what a save records is what the next page starts from. */
#[RunTestsInSeparateProcesses]
final class ChoiceTest extends SharedFormTestBase
{
    protected static $modules = ['node', 'field', 'options', 'taxonomy', 'collaborate'];

    public function testATermsParentsAreTheSameOnceSaved(): void
    {
        Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
        $parent = Term::create(['vid' => 'tags', 'name' => 'Parent']);
        $parent->save();
        $term = Term::create(['vid' => 'tags', 'name' => 'Before']);
        $term->save();
        $this->drupalLogin($this->drupalCreateUser(['use collaborate', 'administer taxonomy']));
        $this->drupalGet($term->toUrl('edit-form'));
        // A draft from before holds the number the form starts from: joined again, it takes the option's key.
        $scope = $this->grantScope();
        $former = ['parent[]' => ['type' => 'value', 'initial' => [0], 'formName' => 'parent[]']] + $scope['fields'];
        $this->journal()->join($scope['id'], $former, $scope['requestedAt'] ?? 0.0);
        self::assertSame([], $this->joinDraft()['conflicts']);

        $this->saveShared(['name[0][value]' => 'After']);
        $this->drupalGet($term->toUrl('edit-form'));
        self::assertSame([], $this->joinDraft()['conflicts']);

        $this->saveShared(['parent' => [(string) $parent->id()]]);
        $this->drupalGet($term->toUrl('edit-form'));
        self::assertSame([], $this->joinDraft()['conflicts']);
        self::assertSame([(string) $parent->id()], $this->initial('parent[]'));
    }

    public function testAChoiceOrANumberIsTheSameOnceSaved(): void
    {
        $this->drupalCreateContentType(['type' => 'article']);
        $values = ['settings' => ['allowed_values' => [1 => 'One', 2 => 'Two', 3 => 'Three']]];
        $many = ['cardinality' => -1] + $values;
        $this->articleField('field_one', 'list_integer', 'options_select', $values);
        $this->articleField('field_many', 'list_integer', 'options_select', $many);
        $this->articleField('field_radio', 'list_integer', 'options_buttons', $values);
        $this->articleField('field_boxes', 'list_integer', 'options_buttons', $many);
        $this->articleField('field_flag', 'boolean', 'boolean_checkbox');
        $this->articleField('field_count', 'integer', 'number');
        $this->articleField('field_price', 'decimal', 'number');
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Choices']);
        $this->drupalLogin($this->drupalCreateUser(['use collaborate', 'edit any article content', 'access content']));
        $filled = [
            'field_one' => '2',
            'field_many' => ['1', '3'],
            'field_radio' => '3',
            'field_boxes[2]' => '2',
            'field_flag[value]' => '1',
            'field_count[0][value]' => '7',
            'field_price[0][value]' => '1.50',
        ];
        $emptied = [
            'field_one' => '_none',
            'field_many' => [],
            'field_radio' => '_none',
            'field_boxes[2]' => false,
            'field_flag[value]' => false,
            'field_count[0][value]' => '',
            'field_price[0][value]' => '',
        ];
        // Each database writes a decimal its own way: this one as 2.50, or the one above as 1.5.
        $typed = ['field_price[0][value]' => '2.5'];
        foreach ([[], $filled, [], $typed, $emptied] as $step => $choices) {
            $this->drupalGet($node->toUrl('edit-form'));
            $this->saveShared($choices);
            $this->drupalGet($node->toUrl('edit-form'));
            self::assertSame([], $this->joinDraft()['conflicts'], 'Step ' . $step);
            self::assertSame([null, '1.5', '1.5', '2.5', null][$step], $this->initial('field_price[0][value]'));
            if ($filled === $choices) {
                self::assertSame('2', $this->initial('field_one'));
                self::assertSame(['1', '3'], $this->initial('field_many[]'));
                self::assertSame('3', $this->initial('field_radio'));
            }
        }
        self::assertTrue($this->stored($node)->get('field_one')->isEmpty());
        self::assertTrue($this->stored($node)->get('field_boxes')->isEmpty());
    }
}
