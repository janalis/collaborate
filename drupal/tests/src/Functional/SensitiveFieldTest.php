<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\collaborate\Bridge\LoadedRecord;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** A field whose name the configuration holds sensitive is out of the draft, wherever the form edits it. */
#[RunTestsInSeparateProcesses]
final class SensitiveFieldTest extends SharedFormTestBase
{
    private const string SECRET = 'Kept to its page';

    protected static $modules = ['node', 'field', 'options', 'inline_entity_form', 'paragraphs', 'collaborate'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->drupalCreateContentType(['type' => 'article']);
        $this->drupalCreateContentType(['type' => 'page']);
        ParagraphsType::create(['id' => 'quote', 'label' => 'Quote'])->save();
        // On a paragraph, on an entity edited inline, and on the article itself, a value and a list.
        $this->field('paragraph', 'quote', 'field_text');
        $this->field('paragraph', 'quote', 'api_key');
        $this->field('paragraph', 'quote', 'backup_codes', -1);
        $this->field('node', 'page', 'api_key');
        $this->field('node', 'article', 'backup_codes', -1);
        $this->articleField('field_parts', 'entity_reference_revisions', 'paragraphs', [
            'cardinality' => -1,
            'settings' => ['target_type' => 'paragraph'],
        ]);
        $this->articleField(
            'field_page',
            'entity_reference',
            'inline_entity_form_simple',
            [],
            [
                'settings' => ['handler_settings' => ['target_bundles' => ['page' => 'page']]],
            ],
        );
        $this->articleField('field_kinds', 'list_string', 'options_buttons', [
            'cardinality' => -1,
            'settings' => ['allowed_values' => ['token' => 'Token', 'other' => 'Other']],
        ]);
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'edit any article content',
            'edit any page content',
            'access content',
        ]));
    }

    public function testASensitiveNameIsOutOfTheDraftAtEveryLevel(): void
    {
        $this->drupalGet($this->node()->toUrl('edit-form'));

        $fields = $this->grantScope()['fields'];
        self::assertSame([], preg_grep('/api_key|backup_codes/', array_keys($fields)));
        self::assertStringNotContainsString(self::SECRET, json_encode($fields, \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(self::SECRET, json_encode($this->joinDraft(), \JSON_THROW_ON_ERROR));
        // What is beside it is still shared, and an option is a value, whatever its key.
        self::assertArrayHasKey('field_parts[p0][subform][field_text][0][value]', $fields);
        self::assertArrayHasKey('field_parts[__name__][subform][field_text][0][value]', $fields);
        self::assertArrayHasKey('field_page[0][inline_entity_form][title][0][value]', $fields);
        self::assertArrayHasKey('field_kinds[token]', $fields);
        // The page's script follows the lists the draft carries: it would remove the items of another.
        $this->assertSession()->elementExists('css', '[data-collaborate-collection="field_parts"]');
        $this->assertSession()->elementNotExists('css', '[data-collaborate-collection*="backup_codes"]');
        // The page's own control still shows it, and what it loaded is told by a digest alone.
        $this->assertSession()->fieldValueEquals('field_parts[p0][subform][api_key][0][value]', self::SECRET);
        $loaded = $this->assertSession()->hiddenFieldExists(LoadedRecord::CONTROL)->getValue();
        self::assertIsString($loaded);
        self::assertMatchesRegularExpression('/^\d+\.[\w-]{43}$/D', $loaded);
    }

    public function testAColleaguesSensitiveValueIsRefusedAndKept(): void
    {
        foreach (['field_parts[p0][subform]', 'field_page[0][inline_entity_form]'] as $nested) {
            $node = $this->node();
            $this->drupalGet($node->toUrl('edit-form'));
            $ours = $this->openedPage();
            $theirs = ['title[0][value]' => 'Theirs'];
            $this->saveShared([$nested . '[api_key][0][value]' => 'Their own'] + $theirs);
            $this->saveOpened($ours, ['field_kinds[other]' => 'other'] + $theirs);

            $this->assertSession()->pageTextContains('modified by another user');
            $this->drupalGet($node->toUrl('edit-form'));
            $this->assertSession()->fieldValueEquals($nested . '[api_key][0][value]', 'Their own');
        }
    }

    public function testASensitiveValueIsSavedWithItsOwnPage(): void
    {
        $node = $this->node();
        $this->drupalGet($node->toUrl('edit-form'));
        $this->saveShared([
            'field_parts[p0][subform][field_text][0][value]' => 'New text',
            'field_parts[p0][subform][api_key][0][value]' => 'New key',
            'backup_codes[p0][value]' => 'New code',
        ]);

        $this->drupalGet($node->toUrl('edit-form'));
        $this->assertSession()->fieldValueEquals('field_parts[p0][subform][field_text][0][value]', 'New text');
        $this->assertSession()->fieldValueEquals('field_parts[p0][subform][api_key][0][value]', 'New key');
        $this->assertSession()->fieldValueEquals('backup_codes[p0][value]', 'New code');
        self::assertSame([], $this->joinDraft()['conflicts']);
    }

    private function field(string $type, string $bundle, string $name, int $cardinality = 1): void
    {
        if (null === FieldStorageConfig::loadByName($type, $name)) {
            FieldStorageConfig::create([
                'field_name' => $name,
                'entity_type' => $type,
                'type' => 'string',
                'cardinality' => $cardinality,
            ])->save();
        }
        FieldConfig::create(['field_name' => $name, 'entity_type' => $type, 'bundle' => $bundle])->save();
        $displays = \Drupal::service('entity_display.repository');
        self::assertInstanceOf(EntityDisplayRepositoryInterface::class, $displays);
        $displays->getFormDisplay($type, $bundle)->setComponent($name, ['type' => 'string_textfield'])->save();
    }

    private function node(): NodeInterface
    {
        $secret = ['api_key' => self::SECRET];
        $part = Paragraph::create(['type' => 'quote', 'field_text' => 'Text', 'backup_codes' => [self::SECRET]]
        + $secret);

        return $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Before',
            'backup_codes' => [self::SECRET],
            'field_parts' => [$part],
            'field_page' => [$this->drupalCreateNode(['type' => 'page', 'title' => 'Inline'] + $secret)],
            'changed' => time() - 1000,
        ]);
    }
}
