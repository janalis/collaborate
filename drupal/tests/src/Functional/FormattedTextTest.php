<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\collaborate\Storage\Schema;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\editor\Entity\Editor;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** A formatted text field, shared as rich text when CKEditor 5 edits it, and only then. */
#[RunTestsInSeparateProcesses]
final class FormattedTextTest extends BrowserTestBase
{
    protected static $modules = ['node', 'field', 'text', 'filter', 'editor', 'ckeditor5', 'collaborate'];

    protected $defaultTheme = 'stark';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::default()->install();
        $this->drupalCreateContentType(['type' => 'article']);
        FilterFormat::create(['format' => 'full', 'name' => 'Full', 'filters' => []])->save();
        FilterFormat::create(['format' => 'plain', 'name' => 'Plain', 'filters' => []])->save();
        Editor::create([
            'format' => 'full',
            'editor' => 'ckeditor5',
            'settings' => ['toolbar' => ['items' => []], 'plugins' => []],
            'image_upload' => ['status' => false],
        ])->save();
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'edit any article content',
            'access content',
            'use text format full',
            'use text format plain',
        ]));
    }

    public function testAFormatEditedWithCkeditor5IsSharedAsRichTextAndAPlainOneAsText(): void
    {
        self::assertSame('rich', $this->fields($this->article('full'))['full:body[0][value]']['type'] ?? null);
        self::assertSame('text', $this->fields($this->article('plain'))['plain:body[0][value]']['type'] ?? null);
    }

    public function testAMultiValueFieldsTextsAreSharedAsTheirFormatsEditorHasThem(): void
    {
        FieldStorageConfig::create([
            'field_name' => 'field_texts',
            'entity_type' => 'node',
            'type' => 'text_long',
            'cardinality' => -1,
        ])->save();
        FieldConfig::create(['field_name' => 'field_texts', 'entity_type' => 'node', 'bundle' => 'article'])->save();
        $displays = \Drupal::service('entity_display.repository');
        self::assertInstanceOf(EntityDisplayRepositoryInterface::class, $displays);
        $displays->getFormDisplay('node', 'article')->setComponent('field_texts', ['type' => 'text_textarea'])->save();
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'field_texts' => [
                ['value' => '<p>Rich</p>', 'format' => 'full'],
                ['value' => 'Text', 'format' => 'plain'],
            ],
        ]);

        $fields = $this->fields($node);
        self::assertSame('rich', $fields['full:field_texts[p0][value]']['type'] ?? null);
        self::assertSame('<p>Rich</p>', $fields['full:field_texts[p0][value]']['initial'] ?? null);
        self::assertSame('text', $fields['plain:field_texts[p1][value]']['type'] ?? null);
        // One a peer adds starts in the default format.
        self::assertSame('rich', $fields['full:field_texts[__name__][value]']['type'] ?? null);

        $this->config('collaborate.settings')->set('drafts.rich_text', false)->save();
        $this->resetAll();
        // An item added would start in an editor the draft does not follow: the list stays out of it, whole.
        self::assertSame(
            [],
            array_filter(array_keys($this->fields($node)), static fn(int|string $name): bool => str_contains(
                (string) $name,
                'field_texts',
            )),
        );
    }

    public function testWithoutRichTextAFormatEditedWithAnEditorStaysOutOfTheDraft(): void
    {
        $this->config('collaborate.settings')->set('drafts.rich_text', false)->save();
        $this->resetAll();

        // Its textarea is hidden behind an editor the draft does not follow, and its format goes with it.
        $fields = $this->fields($this->article('full'));
        self::assertArrayNotHasKey('full:body[0][value]', $fields);
        self::assertArrayNotHasKey('body[0][format]', $fields);
        self::assertArrayHasKey('title[0][value]', $fields);
        self::assertSame('text', $this->fields($this->article('plain'))['plain:body[0][value]']['type'] ?? null);
    }

    /** The form shown again after an error holds what was submitted, and the record is in another format. */
    public function testATextShownAgainInAnotherFormatThanStoredIsNotShared(): void
    {
        $this->drupalGet($this->article('plain')->toUrl('edit-form'));
        $this->submitForm([
            'title[0][value]' => '',
            'body[0][value]' => 'Filtered',
            'body[0][format]' => 'full',
        ], 'Save');
        $this->assertSession()->fieldValueEquals('body[0][value]', 'Filtered');
        $fields = $this->shown();
        self::assertArrayHasKey('title[0][value]', $fields);
        self::assertSame([], array_filter(array_keys($fields), static fn(int|string $name): bool => str_contains(
            (string) $name,
            'body',
        )));
    }

    /** As does one rebuilt by "Add another item", whose defaults are what was submitted. */
    public function testATextRebuiltInAnotherFormatThanStoredIsNotShared(): void
    {
        FieldStorageConfig::create([
            'field_name' => 'field_notes',
            'entity_type' => 'node',
            'type' => 'string',
            'cardinality' => -1,
        ])->save();
        FieldConfig::create(['field_name' => 'field_notes', 'entity_type' => 'node', 'bundle' => 'article'])->save();
        $displays = \Drupal::service('entity_display.repository');
        self::assertInstanceOf(EntityDisplayRepositoryInterface::class, $displays);
        $displays
            ->getFormDisplay('node', 'article')
            ->setComponent('field_notes', ['type' => 'string_textfield'])
            ->save();
        $this->drupalGet($this->article('plain')->toUrl('edit-form'));
        $this->submitForm(['body[0][format]' => 'full'], 'Add another item');
        $fields = $this->shown();
        self::assertArrayHasKey('field_notes[__collection__]', $fields);
        self::assertSame([], array_filter(array_keys($fields), static fn(int|string $name): bool => str_contains(
            (string) $name,
            'body',
        )));
    }

    private function article(string $format): NodeInterface
    {
        return $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'body' => ['value' => '<p>Body</p>', 'format' => $format],
        ]);
    }

    /** @return array<array-key, mixed> the fields the node's edit form shares, by name */
    private function fields(NodeInterface $node): array
    {
        $this->drupalGet($node->toUrl('edit-form'));

        return $this->shown();
    }

    /** @return array<array-key, mixed> the fields the form on the page shares, by name */
    private function shown(): array
    {
        $form = $this->assertSession()->elementExists('css', 'form[data-collaborate]');
        // @mago-expect analysis:mixed-assignment the page's configuration, checked right below
        $configuration = json_decode(
            (string) $form->getAttribute('data-collaborate'),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($configuration);
        self::assertIsString($configuration['grant'] ?? null);
        // @mago-expect analysis:mixed-assignment the grant's scope, checked right below
        $scope = json_decode(
            (string) base64_decode(explode('.', $configuration['grant'])[0], true),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($scope);
        self::assertIsArray($scope['fields'] ?? null);

        return $scope['fields'];
    }
}
