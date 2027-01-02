<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\collaborate\Bridge\LoadedRecord;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\editor\Entity\Editor;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** A list of formatted texts, each in a format of its own, between two pages that follow its draft. */
#[Group('collaborate')]
#[RunTestsInSeparateProcesses]
final class FormattedListTest extends SharedFormTestBase
{
    protected static $modules = [
        'node',
        'field',
        'text',
        'filter',
        'editor',
        'ckeditor5',
        'taxonomy',
        'paragraphs',
        'collaborate',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->drupalCreateContentType(['type' => 'article']);
        foreach (['full', 'plain'] as $weight => $format) {
            FilterFormat::create(['format' => $format, 'name' => $format, 'weight' => $weight])->save();
        }
        Editor::create([
            'format' => 'full',
            'editor' => 'ckeditor5',
            'settings' => ['toolbar' => ['items' => []], 'plugins' => []],
            'image_upload' => ['status' => false],
        ])->save();
        $this->articleField('field_texts', 'text_long', 'text_textarea', ['cardinality' => -1]);
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'edit any article content',
            'access content',
            'use text format full',
            'use text format plain',
        ]));
    }

    /** The draft of a text names its format: an item a colleague added and saved changed nothing out of the draft. */
    public function testAnItemAColleagueAddedIsNoChangeOutOfTheDraft(): void
    {
        $node = $this->node(['plain']);
        $this->drupalGet($node->toUrl('edit-form'));
        $before = $this->loaded();
        $this->saveShared(['field_texts[t1][value]' => 'Added', 'field_texts[t1][format]' => 'full']);
        self::assertCount(2, $this->stored($node)->get('field_texts'));
        $this->drupalGet($node->toUrl('edit-form'));
        self::assertSame($before, $this->loaded());
    }

    public function testAnItemRemovedAfterAColleaguesSaveIsNoChangeOutOfTheDraft(): void
    {
        $node = $this->node(['plain', 'plain']);
        $this->drupalGet($node->toUrl('edit-form'));
        $this->submitForm([], 'field_texts_1_remove_button');
        $ours = $this->openedPage();
        $this->drupalGet($node->toUrl('edit-form'));
        $this->saveShared(['title[0][value]' => 'Theirs']);
        $this->saveOpened($ours, ['title[0][value]' => 'Theirs']);
        $this->assertSession()->pageTextNotContains('modified by another user');
        self::assertCount(1, $this->stored($node)->get('field_texts'));
    }

    /** The default format is the one of an item a peer adds, whose definition would take the text for a new one. */
    public function testATextShownAgainInTheDefaultFormatIsMarkedAsKept(): void
    {
        $this->drupalGet($this->node(['plain', 'plain'])->toUrl('edit-form'));
        $this->submitForm(['title[0][value]' => '', 'field_texts[p0][format]' => 'full'], 'Save');
        $kept = $this->xpath('//textarea[@data-collaborate-kept]/@name');
        self::assertSame(['field_texts[p0][value]'], array_map(static fn($name): string => $name->getText(), $kept));
        self::assertArrayHasKey('plain:field_texts[p1][value]', $this->grantScope()['fields']);
    }

    /** Drupal lets no one choose a format a site disabled, and its id stays in the fields that took it. */
    public function testAFormatDisabledSinceKeepsNoListOutOfTheDraft(): void
    {
        $old = FilterFormat::create(['format' => 'old', 'name' => 'Old']);
        $old->save();
        $field = FieldConfig::loadByName('node', 'article', 'field_texts');
        self::assertInstanceOf(FieldConfig::class, $field);
        $field->setSetting('allowed_formats', ['plain', 'old'])->save();
        $node = $this->node(['plain']);
        $shared = function () use ($node): bool {
            $this->drupalGet($node->toUrl('edit-form'));

            return isset($this->grantScope()['fields']['field_texts[__collection__]']);
        };
        self::assertFalse($shared());
        $old->disable()->save();
        self::assertTrue($shared());
        // None is left to choose.
        $field->setSetting('allowed_formats', ['old'])->save();
        self::assertFalse($shared());
    }

    /** Paragraph types may have one field, with options of their own: an item a peer adds may be of any. */
    public function testParagraphTypesOfOneFieldOfferTheOptionsOfEach(): void
    {
        FieldStorageConfig::create([
            'field_name' => 'field_topic',
            'entity_type' => 'paragraph',
            'type' => 'entity_reference',
            'settings' => ['target_type' => 'taxonomy_term'],
        ])->save();
        $displays = \Drupal::service('entity_display.repository');
        self::assertInstanceOf(EntityDisplayRepositoryInterface::class, $displays);
        $offered = ['_none'];
        foreach (['first', 'second'] as $type) {
            Vocabulary::create(['vid' => $type, 'name' => $type])->save();
            $term = Term::create(['vid' => $type, 'name' => $type]);
            $term->save();
            $offered[] = (string) $term->id();
            ParagraphsType::create(['id' => $type, 'label' => $type])->save();
            FieldConfig::create([
                'field_name' => 'field_topic',
                'entity_type' => 'paragraph',
                'bundle' => $type,
                'settings' => ['handler' => 'default', 'handler_settings' => ['target_bundles' => [$type => $type]]],
            ])->save();
            $displays
                ->getFormDisplay('paragraph', $type)
                ->setComponent('field_topic', ['type' => 'options_select'])
                ->save();
        }
        $this->articleField('field_parts', 'entity_reference_revisions', 'paragraphs', [
            'cardinality' => -1,
            'settings' => ['target_type' => 'paragraph'],
        ]);
        $this->drupalGet($this->node(['plain'])->toUrl('edit-form'));
        $topic = $this->grantScope()['fields']['field_parts[__name__][subform][field_topic]'] ?? null;
        self::assertNotNull($topic);
        self::assertSame($offered, $topic['options'] ?? null);
    }

    private function loaded(): string
    {
        $value = $this->assertSession()->hiddenFieldExists(LoadedRecord::CONTROL)->getValue();
        self::assertIsString($value);

        return explode('.', $value, 2)[1] ?? '';
    }

    /** @param list<string> $formats */
    private function node(array $formats): NodeInterface
    {
        return $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Before',
            'field_texts' => array_map(static fn(string $format): array => [
                'value' => 'Text',
                'format' => $format,
            ], $formats),
            'changed' => time() - 1000,
        ]);
    }
}
