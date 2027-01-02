<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\Component\Uuid\Php;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\editor\Entity\Editor;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Janalis\Collaborate\Draft\DraftJournal;
use Janalis\Collaborate\Draft\FieldNames;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\BrowserKit\AbstractBrowser;

/**
 * Editors who may not use the same text formats, on one draft.
 *
 * @phpstan-import-type View from DraftJournal
 */
#[RunTestsInSeparateProcesses]
final class TextFormatAccessTest extends SharedFormTestBase
{
    protected static $modules = [
        'node',
        'field',
        'text',
        'filter',
        'editor',
        'ckeditor5',
        'inline_entity_form',
        'options',
        'paragraphs',
        'collaborate',
        'collaborate_test_access',
    ];

    private const array WRITER = [
        'use collaborate',
        'access content',
        'create article content',
        'edit any article content',
        'use text format basic',
        'use text format limited',
    ];

    private const array EDITOR = [...self::WRITER, 'use text format full'];

    /** The status the draft's server answered last. */
    private int $answered = 0;

    /** @var array{grant: string, url: string, csrf: string} the configuration of the form opened last */
    private array $shared = ['grant' => '', 'url' => '', 'csrf' => ''];

    protected function setUp(): void
    {
        parent::setUp();
        $this->drupalCreateContentType(['type' => 'article']);
        $filtered = [
            'filter_html' => [
                'status' => true,
                'settings' => [
                    'allowed_html' => '<p> <br> <strong>',
                    'filter_html_help' => false,
                    'filter_html_nofollow' => false,
                ],
            ],
        ];
        foreach (['basic' => $filtered, 'limited' => $filtered, 'full' => []] as $format => $filters) {
            FilterFormat::create([
                'format' => $format,
                'name' => ucfirst($format),
                'filters' => $filters,
                // Who may use it starts with it.
                'weight' => 'full' === $format ? -5 : 0,
            ])->save();
        }
        foreach (['basic', 'full'] as $format) {
            Editor::create([
                'format' => $format,
                'editor' => 'ckeditor5',
                'settings' => ['toolbar' => ['items' => ['bold']], 'plugins' => []],
                'image_upload' => ['status' => false],
            ])->save();
        }
    }

    /** Its entries are one list, and an entry added later any of them: the editor's page keeps the field to itself. */
    public function testAFieldWithAnItemInAFormatTheEditorMayNotUseStaysOutOfTheirDraft(): void
    {
        $this->articleField('field_texts', 'text_long', 'text_textarea', ['cardinality' => -1]);
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'field_texts' => [
                ['value' => '<p>Withheld</p>', 'format' => 'full'],
                ['value' => '<p>Open</p>', 'format' => 'basic'],
            ],
        ]);
        $this->open($node, $this->drupalCreateUser(self::EDITOR));
        self::assertArrayHasKey(FieldNames::collection('field_texts'), $this->joinDraft()['fields']);
        $this->assertSession()->elementExists('css', '[data-collaborate-collection="field_texts"]');

        $this->open($node, $this->drupalCreateUser(self::WRITER));
        self::assertSame([], $this->named('field_texts', $this->grantScope()['fields']));
        // Its script follows no row of it, and removes none.
        $this->assertSession()->elementNotExists('css', '[data-collaborate-collection]');
        $joined = $this->joined();
        self::assertStringNotContainsString('Withheld', json_encode($joined, \JSON_THROW_ON_ERROR));
        self::assertSame(400, $this->append($joined, 'basic:field_texts[p0][value]', 'operations'));

        $this->open($node);
        $this->saveShared(['title[0][value]' => 'Renamed']);
        self::assertSame('Renamed', $this->stored($node)->label());
        self::assertSame(
            [
                ['value' => '<p>Withheld</p>', 'format' => 'full'],
                ['value' => '<p>Open</p>', 'format' => 'basic'],
            ],
            $this->texts($this->stored($node), 'field_texts'),
        );
    }

    /** A list takes a text in any format of its field, which a colleague may add and not have saved. */
    public function testAListOfFormattedTextsIsSharedWithWhoMayUseEveryFormatItTakes(): void
    {
        $this->articleField('field_texts', 'text_long', 'text_textarea', ['cardinality' => -1]);
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'field_texts' => [
                ['value' => '<p>Open</p>', 'format' => 'basic'],
            ],
        ]);
        $writer = $this->drupalCreateUser(self::WRITER);
        $this->open($node, $writer);
        self::assertSame([], $this->named('field_texts', $this->grantScope()['fields']));

        $this->allow('node', 'article', 'field_texts');
        $this->open($node);
        self::assertSame(['p0'], $this->initial(FieldNames::collection('field_texts')));
    }

    public function testAParagraphsTextInAFormatTheEditorMayNotUseKeepsTheFieldOutOfTheirDraft(): void
    {
        $this->paragraphs();
        $this->allow('paragraph', 'rich', 'field_rich', []);
        $this->assertWithheld($this->nodeOf([
            ['rich', 'Secret', 'full'],
            ['rich', 'Open',   'basic'],
        ]));
    }

    /** Paragraphs builds no control of one its user may not edit: there is none to tell it by. */
    public function testAParagraphTheEditorMayNotEditKeepsTheFieldOutOfTheirDraft(): void
    {
        $this->paragraphs();
        $this->assertWithheld($this->nodeOf([['rich', 'Withheld', 'basic']]));
        $this->assertWithheld($this->nodeOf([
            ['rich', 'Open',     'basic'],
            ['rich', 'Withheld', 'basic'],
        ]));
    }

    /** A type withheld altogether has fields of the names of another's, which would grant them. */
    public function testAParagraphTypeTheEditorMayNotEditKeepsTheFieldOutOfTheirDraft(): void
    {
        $this->paragraphs(['rich', 'locked']);
        $node = $this->nodeOf([['rich', 'Open', 'basic']]);
        $editor = $this->drupalCreateUser(self::EDITOR);
        $this->open($node, $editor);
        $joined = $this->joined();
        $added = 'nlocked-' . new Php()->generate();
        self::assertSame(200, $this->append($joined, "field_parts[@{$added}]", 'value', [
            'alive' => true,
            'order' => 2,
            'recordId' => null,
        ]));
        $this->open($node, $this->drupalCreateUser(self::WRITER));
        self::assertSame([], $this->named('field_parts', $this->joined()['fields']));
    }

    /** An inline form's entity is withheld as a paragraph is: of one page, of a type, or of its creation. */
    public function testInlineEntitiesAreSharedWithWhoMayCreateAndEditThemAll(): void
    {
        $this->drupalCreateContentType(['type' => 'page']);
        $this->articleField('field_pages', 'entity_reference', 'inline_entity_form_simple', [
            'cardinality' => -1,
            'settings' => ['target_type' => 'node'],
        ]);
        $field = FieldConfig::loadByName('node', 'article', 'field_pages');
        self::assertInstanceOf(FieldConfig::class, $field);
        $field->setSetting('handler_settings', ['target_bundles' => ['page' => 'page']])->save();
        $this->allow('node', 'page', 'body');
        $own = [...self::WRITER, 'create page content', 'edit own page content'];
        $all = [...self::WRITER, 'create page content', 'edit any page content'];
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'field_pages' => [
                $this->drupalCreateNode([
                    'type' => 'page',
                    'title' => 'Inline',
                    'body' => ['value' => 'Body', 'format' => 'basic'],
                ]),
            ],
        ]);
        $shared = [];
        foreach ([
            'all' => $all,
            'own' => $own,
            'create' => array_diff($all, ['edit any page content']),
            'edit' => array_diff($all, ['create page content']),
        ] as $may => $permissions) {
            $this->open($node, $this->drupalCreateUser(array_values($permissions)));
            $shared[$may] = [] !== $this->named('field_pages', $this->grantScope()['fields']);
        }
        self::assertSame(['all' => true, 'own' => false, 'create' => false, 'edit' => false], $shared);

        // One added starts in the editor's default format, whichever the first one is in.
        $limited = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'field_pages' => [
                $this->drupalCreateNode([
                    'type' => 'page',
                    'title' => 'Inline',
                    'body' => ['value' => 'Body', 'format' => 'limited'],
                ]),
            ],
        ]);
        $this->open($limited, $this->drupalCreateUser($all));
        $fields = $this->grantScope()['fields'];
        self::assertArrayHasKey('limited:field_pages[p0][inline_entity_form][body][0][value]', $fields);
        $added = $fields['basic:field_pages[__name__][inline_entity_form][body][0][value]'] ?? null;
        self::assertSame(['rich', ''], [$added['type'] ?? null, $added['initial'] ?? null]);
    }

    /** What a widget's own settings leave out of every item is withheld from no one: a link without a text. */
    public function testAListWhoseSettingsHideAControlIsShared(): void
    {
        $installer = \Drupal::service('module_installer');
        self::assertInstanceOf(ModuleInstallerInterface::class, $installer);
        $installer->install(['link']);
        $this->rebuildAll();
        $this->articleField('field_links', 'link', 'link_default', ['cardinality' => -1]);
        $field = FieldConfig::loadByName('node', 'article', 'field_links');
        self::assertInstanceOf(FieldConfig::class, $field);
        $field->setSetting('title', 0)->save();
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'field_links' => [
                ['uri' => 'https://example.com'],
            ],
        ]);
        $this->open($node, $this->drupalCreateUser(self::WRITER));
        self::assertArrayHasKey('field_links[__name__][uri]', $this->grantScope()['fields']);
    }

    /** A type without a field (a divider) is added, removed and moved as the others. */
    public function testParagraphsWithoutAFieldAreShared(): void
    {
        $this->paragraphs();
        ParagraphsType::create(['id' => 'divider', 'label' => 'Divider'])->save();
        $this
            ->config('field.field.node.article.field_parts')
            ->set('settings', [
                'handler' => 'default:paragraph',
                'handler_settings' => ['negate' => 0, 'target_bundles' => ['divider' => 'divider']],
            ])
            ->save();
        $this->rebuildAll();
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'field_parts' => [
                Paragraph::create(['type' => 'divider']),
            ],
        ]);
        $this->open($node, $this->drupalCreateUser(self::WRITER));
        self::assertSame(['p0'], $this->initial(FieldNames::collection('field_parts')));
    }

    /** One of its texts being the same, each paragraph an editor may edit is shared with them. */
    public function testParagraphsTheEditorMayEditAreShared(): void
    {
        $this->paragraphs();
        $this->open($this->nodeOf([
            ['rich', 'One', 'basic'],
            ['rich', 'Two', 'basic'],
        ]), $this->drupalCreateUser(self::WRITER));
        self::assertSame(['p0', 'p1'], $this->initial(FieldNames::collection('field_parts')));
    }

    /** A multiple select posts under a name of its own (`name[]`), which is the draft's. */
    public function testAnItemWhoseMultipleSelectIsWithheldKeepsTheFieldOutOfTheDraft(): void
    {
        $this->paragraphs();
        $this->addField('field_kinds', 'list_string', 'options_select', [
            'cardinality' => -1,
            'settings' => ['allowed_values' => ['a' => 'A', 'b' => 'B']],
        ]);
        $node = $this->nodeOf([
            ['rich', 'Open',  'basic'],
            ['rich', 'Kinds', 'basic'],
        ]);
        $this->open($node, $this->drupalCreateUser(self::EDITOR));
        self::assertArrayHasKey('field_parts[__name__][subform][field_kinds][]', $this->grantScope()['fields']);

        $this->open($node, $this->drupalCreateUser(self::WRITER));
        self::assertSame([], $this->named('field_parts', $this->grantScope()['fields']));

        $this->open($this->nodeOf([['rich', 'Open', 'basic']]));
        self::assertArrayHasKey('field_parts[p0][subform][field_kinds][]', $this->grantScope()['fields']);
    }

    /**
     * Every kind of item crossed with every state of a control its form holds: a list is shared with who may edit all
     * of it, and with no one else.
     */
    public function testAListIsSharedOnlyWithWhoMayEditEveryItemOfIt(): void
    {
        // "other" and "retired" have the field names of "rich"; the field no longer takes "retired".
        $types = ['rich', 'other', 'retired', 'locked'];
        $this->paragraphs($types);
        $this->addField(
            'field_kinds',
            'list_string',
            'options_select',
            [
                'cardinality' => -1,
                'settings' => ['allowed_values' => ['a' => 'A', 'b' => 'B']],
            ],
            $types,
        );
        // A field of its own: an item of another type offers no control for it, having none.
        $this->addField('field_note', 'string', 'string_textfield', [], ['other']);
        $nodes = [
            'own type' => $this->nodeOf([
                ['rich', 'Open',   'basic'],
                ['rich', 'Marked', 'basic'],
            ]),
            'other type' => $this->nodeOf([
                ['rich',  'Open',   'basic'],
                ['other', 'Marked', 'basic'],
            ]),
            'retired type' => $this->nodeOf([
                ['rich',    'Open',   'basic'],
                ['retired', 'Marked', 'basic'],
            ]),
            'denied' => $this->nodeOf([
                ['rich', 'Open',            'basic'],
                ['rich', 'Withheld Marked', 'basic'],
            ]),
        ];
        $full = [];
        foreach (['own type' => 'rich', 'other type' => 'other', 'retired type' => 'retired'] as $kind => $type) {
            $full[$kind] = $this->nodeOf([
                ['rich', 'Open',   'basic'],
                [$type,  'Marked', 'full'],
            ]);
        }
        $this
            ->config('field.field.node.article.field_parts')
            ->set('settings', [
                'handler' => 'default:paragraph',
                'handler_settings' => ['negate' => 0, 'target_bundles' => ['rich' => 'rich', 'other' => 'other']],
            ])
            ->save();
        $this->rebuildAll();
        $this->drupalLogin($this->drupalCreateUser(self::WRITER));

        $states = [
            'enabled' => null,
            'disabled' => ['field_rich', '#disabled'],
            'no access' => ['field_rich', '#access'],
            'multiple select, no access' => ['field_kinds', '#access'],
            'multiple select, disabled' => ['field_kinds', '#disabled'],
        ];
        $shared = [];
        foreach ($states as $state => $withheld) {
            foreach ([false, true] as $new) {
                \Drupal::state()->set(
                    'collaborate_test_access.withheld',
                    null === $withheld
                        ? null
                        : [
                            'widget' => $withheld[0],
                            'property' => $withheld[1],
                            'new' => $new,
                        ],
                );
                if ($new) {
                    // What a colleague adds and has not saved: its type's own form is what tells.
                    $shared["added, {$state}"] = $this->sharesParts($nodes['own type']);
                    continue;
                }
                foreach ($nodes as $kind => $node) {
                    $shared["{$kind}, {$state}"] = $this->sharesParts($node);
                }
                $this->open($nodes['own type']);
                $this->submitForm([], 'field_parts_1_remove');
                $shared["removed, {$state}"] = [] !== $this->named('field_parts', $this->grantScope()['fields']);
            }
        }
        foreach ($full as $kind => $node) {
            $shared["{$kind}, format withheld"] = $this->sharesParts($node);
        }
        // What a page sends for its items' keys tells nothing of them.
        $withheld = [
            'denied' => $nodes['denied'],
            'format withheld' => $full['own type'],
            'no access' => $nodes['own type'],
        ];
        foreach ($withheld as $kind => $node) {
            \Drupal::state()->set(
                'collaborate_test_access.withheld',
                'no access' !== $kind
                    ? null
                    : [
                        'widget' => 'field_rich',
                        'property' => '#access',
                        'new' => false,
                    ],
            );
            foreach ([
                'blank' => '',
                'duplicate' => 'p0',
                'forged' => 'nrich-other',
                'invalid' => '../',
            ] as $how => $key) {
                $this->open($node);
                $keys = $this->getSession()->getPage()->findAll('css', 'input[name$="[_collaborate_key]"]');
                self::assertCount(2, $keys);
                $keys[1]->setValue($key);
                $this->submitForm([], 'field_parts_rich_add_more');
                $shared["{$how} key, {$kind}"] = [] !== $this->named('field_parts', $this->grantScope()['fields']);
            }
        }

        $open = [
            'own type, enabled',
            'other type, enabled',
            'removed, enabled',
            'added, enabled',
        ];
        self::assertSame($open, array_keys(array_filter($shared)));
        self::assertCount(45, $shared);
    }

    /**
     * A list in a paragraph: whichever of its items a control is withheld in, and under whatever key the page names
     * it, the list around it is no one's to share who may not edit it all.
     */
    public function testAControlWithheldInAListWithinAnItemKeepsTheFieldOutOfTheDraft(): void
    {
        $this->paragraphs();
        ParagraphsType::create(['id' => 'group', 'label' => 'group'])->save();
        $this->addField(
            'field_sub',
            'entity_reference_revisions',
            'paragraphs',
            ['cardinality' => -1, 'settings' => ['target_type' => 'paragraph']],
            ['group'],
        );
        $this
            ->config('field.field.paragraph.group.field_sub')
            ->set('settings', [
                'handler' => 'default:paragraph',
                'handler_settings' => ['negate' => 0, 'target_bundles' => ['rich' => 'rich']],
            ])
            ->save();
        $this
            ->config('field.field.node.article.field_parts')
            ->set('settings', [
                'handler' => 'default:paragraph',
                'handler_settings' => ['negate' => 0, 'target_bundles' => ['group' => 'group']],
            ])
            ->save();
        $this->rebuildAll();
        $group = static fn(string ...$texts): Paragraph => Paragraph::create([
            'type' => 'group',
            'field_sub' => array_map(static fn(string $text): Paragraph => Paragraph::create([
                'type' => 'rich',
                'field_rich' => ['value' => $text, 'format' => 'basic'],
            ]), $texts),
        ]);
        $nodes = [
            'first and last' => [$group('Marked', 'Open'), $group('Open', 'Marked')],
            'one alone' => [$group('Open', 'Open'), $group('Open', 'Open', 'Marked')],
        ];
        $this->drupalLogin($this->drupalCreateUser(self::WRITER));
        foreach ($nodes as $where => $parts) {
            $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Shared', 'field_parts' => $parts]);
            \Drupal::state()->delete('collaborate_test_access.withheld');
            self::assertTrue($this->sharesParts($node), $where);
            foreach (['#access', '#disabled'] as $property) {
                \Drupal::state()->set('collaborate_test_access.withheld', [
                    'widget' => 'field_rich',
                    'property' => $property,
                    'new' => false,
                ]);
                self::assertFalse($this->sharesParts($node), $where . ', ' . $property);
                // The items a page adds have keys of its own ("n…").
                $this->submitForm([], 'field_parts_0_subform_field_sub_rich_add_more');
                self::assertSame([], $this->named('field_parts', $this->grantScope()['fields']), $where . ', added');
            }
        }
    }

    /** A page whose text is in another format than its draft's holds none of what a colleague saves of it. */
    public function testAColleaguesTextIsNotSavedOverByAPageThatChoseAnotherFormat(): void
    {
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'body' => ['value' => '<p>Before</p>', 'format' => 'basic'],
            'changed' => time() - 1000,
        ]);
        $this->open($node, $this->drupalCreateUser(self::EDITOR));
        $ours = $this->openedPage();
        $this->saveShared(['body[0][value]' => '<p>Theirs</p>']);
        $this->saveOpened($ours, ['body[0][format]' => 'full', 'body[0][value]' => '<p>Ours</p>']);
        $this->assertSession()->pageTextContains('modified by another user');
        self::assertSame('<p>Theirs</p>', $this->stored($node)->get('body')->getValue()[0]['value'] ?? null);
    }

    /** Nor does a page a list is withheld from, or one whose select has too many options for its grant. */
    public function testAColleaguesChangeOfAFieldThePageKeepsIsNotSavedOver(): void
    {
        $this->articleField('field_texts', 'text_long', 'text_textarea', ['cardinality' => -1]);
        $this->articleField('field_choice', 'list_string', 'options_select', [
            'settings' => ['allowed_values' => ['a' => 'A', 'b' => 'B', 'c' => 'C']],
        ]);
        $this->drupalLogin($this->drupalCreateUser(self::WRITER));
        $large = str_repeat('x', 300_000);
        $changes = [
            'a list' => [[], 'field_texts', [['value' => 'Theirs', 'format' => 'full']]],
            'a large select' => [[$large => true], 'field_choice', 'b'],
            'a choice not offered' => [['c' => false], 'field_choice', 'c'],
        ];
        foreach ($changes as $what => [$options, $field, $theirs]) {
            \Drupal::state()->set('collaborate_test_access.options', $options);
            $node = $this->drupalCreateNode([
                'type' => 'article',
                'title' => 'Before',
                'field_texts' => [['value' => 'Withheld', 'format' => 'full']],
                'field_choice' => 'a',
                'changed' => time() - 1000,
            ]);
            $this->open($node);
            $ours = $this->openedPage();
            $this->stored($node)->set($field, $theirs)->save();
            $saved = $this->stored($node)->get($field)->getString();
            $this->saveOpened($ours, ['title[0][value]' => 'Ours']);
            self::assertSame('Before', $this->stored($node)->label(), $what);
            self::assertSame($saved, $this->stored($node)->get($field)->getString(), $what);
        }
    }

    /** Core's widgets show none for a choice their user is not offered: the grant tells it, or a page takes none for it. */
    public function testAGrantTellsTheChoicesItsUserIsNotOffered(): void
    {
        $this->paragraphs();
        $choices = ['settings' => ['allowed_values' => ['a' => 'A', 'b' => 'B', 'c' => 'C']]];
        $this->addField('field_choice', 'list_string', 'options_select', $choices);
        ParagraphsType::create(['id' => 'group', 'label' => 'group'])->save();
        $this->addField(
            'field_sub',
            'entity_reference_revisions',
            'paragraphs',
            ['cardinality' => -1, 'settings' => ['target_type' => 'paragraph']],
            ['group'],
        );
        $takes = static fn(string ...$types): array => [
            'handler' => 'default:paragraph',
            'handler_settings' => ['negate' => 0, 'target_bundles' => array_combine($types, $types)],
        ];
        $this->config('field.field.paragraph.group.field_sub')->set('settings', $takes('rich'))->save();
        $this->config('field.field.node.article.field_parts')->set('settings', $takes('rich', 'group'))->save();
        $this->rebuildAll();
        $this->drupalLogin($this->drupalCreateUser(self::WRITER));
        $part = static fn(string $choice): Paragraph => Paragraph::create([
            'type' => 'rich',
            'field_rich' => ['value' => 'Open', 'format' => 'basic'],
            'field_choice' => $choice,
        ]);
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'field_parts' => [
                $part('a'),
                $part('c'),
                Paragraph::create(['type' => 'group', 'field_sub' => [$part('c')]]),
            ],
        ]);
        $initial = fn(): array => array_filter(
            array_map(
                static fn(array $field): mixed => $field['initial'],
                $this->named('[field_choice]', $this->grantScope()['fields']),
            ),
            static fn(string $name): bool => !str_contains($name, FieldNames::PLACEHOLDER),
            \ARRAY_FILTER_USE_KEY,
        );
        $display = \Drupal::service('entity_display.repository');
        self::assertInstanceOf(EntityDisplayRepositoryInterface::class, $display);
        foreach (['options_select', 'options_buttons'] as $widget) {
            $display->getFormDisplay('paragraph', 'rich')->setComponent('field_choice', ['type' => $widget])->save();
            // Left out of what the widget is given, or taken out of its control once built.
            foreach (['options' => ['c' => false], 'unoffered' => 'c'] as $how => $state) {
                \Drupal::state()->set('collaborate_test_access.' . $how, $state);
                $this->open($node);
                $told = $initial();
                self::assertSame(['a', 'c', 'c'], array_values($told), $widget . ', ' . $how);
                $this->submitForm([], 'field_parts_rich_add_more');
                self::assertEquals($told, array_intersect_key($initial(), $told), $widget . ', rebuilt');
                $this->submitForm([], 'field_parts_rich_add_more');
                self::assertEquals($told, array_intersect_key($initial(), $told), $widget . ', again');
                \Drupal::state()->delete('collaborate_test_access.' . $how);
            }
        }
    }

    /** A rebuild's items are what the page sent, which is not the choice it was not shown, stored or not. */
    public function testAGrantTellsThemOnceItsFormIsRebuilt(): void
    {
        $this->choices();
        $this->drupalLogin($this->drupalCreateUser(self::WRITER));
        $field = FieldConfig::loadByName('node', 'article', 'field_choice');
        self::assertInstanceOf(FieldConfig::class, $field);
        $field->setDefaultValue('c')->save();
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Shared', 'field_choice' => 'c']);
        \Drupal::state()->set('collaborate_test_access.options', ['c' => false]);
        foreach ([$node->toUrl('edit-form'), 'node/add/article'] as $page) {
            $this->drupalGet($page);
            self::assertSame('c', $this->initial('field_choice'));
            $this->submitForm([], 'field_texts_add_more');
            self::assertSame('c', $this->initial('field_choice'));
        }
    }

    /** A form that saves and stays tells what its record holds since. */
    public function testAGrantTellsThemNoMoreOnceItsFormSavedAnother(): void
    {
        $this->choices();
        $this->drupalLogin($this->drupalCreateUser(self::WRITER));
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Shared', 'field_choice' => 'c']);
        \Drupal::state()->set('collaborate_test_access.options', ['c' => false]);
        \Drupal::state()->set('collaborate_test_access.stays', true);
        $this->drupalGet($node->toUrl('edit-form'));
        self::assertSame('c', $this->initial('field_choice'));
        $this->submitForm([], 'Save');
        self::assertSame('', $this->stored($node)->get('field_choice')->getString());
        self::assertSame('_none', $this->initial('field_choice'));
    }

    /** A colleague saved a choice this page's user is not offered: their own pick is saved over it, which they saw. */
    public function testAPickIsSavedOverAColleaguesChoiceNotOffered(): void
    {
        $this->choices();
        $this->drupalLogin($this->drupalCreateUser(self::WRITER));
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Before',
            'field_choice' => 'a',
            'field_choices' => ['b'],
            'changed' => time() - 1000,
        ]);
        $offered = static fn(bool $is) => \Drupal::state()->set('collaborate_test_access.options', ['c' => $is]);
        $offered(false);
        $this->open($node);
        $ours = $this->openedPage();
        $offered(true);
        $this->open($node);
        $this->saveShared(['field_choice' => 'c']);
        self::assertSame('c', $this->stored($node)->get('field_choice')->getString());

        $offered(false);
        $this->saveOpened($ours, ['title[0][value]' => 'Ours', 'field_choice' => 'b']);
        $this->assertSession()->pageTextNotContains('modified by another user');
        self::assertSame('Ours', $this->stored($node)->label());
        self::assertSame('b', $this->stored($node)->get('field_choice')->getString());
    }

    /** Each checkbox is a field of its own, and one not offered is no field of the page: it cannot follow it. */
    public function testAPageSavesOverNoColleaguesCheckboxNotOffered(): void
    {
        $this->choices('options_buttons');
        $this->drupalLogin($this->drupalCreateUser(self::WRITER));
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Before',
            'field_choices' => ['b'],
            'changed' => time() - 1000,
        ]);
        \Drupal::state()->set('collaborate_test_access.options', ['c' => false]);
        $this->open($node);
        $ours = $this->openedPage();
        \Drupal::state()->set('collaborate_test_access.options', ['c' => true]);
        $this->open($node);
        $this->saveShared(['field_choices[c]' => true]);
        self::assertSame('b, c', $this->stored($node)->get('field_choices')->getString());

        \Drupal::state()->set('collaborate_test_access.options', ['c' => false]);
        $this->saveOpened($ours, ['title[0][value]' => 'Ours']);
        $this->assertSession()->pageTextContains('modified by another user');
        self::assertSame('b, c', $this->stored($node)->get('field_choices')->getString());

        // One it does not show from the start holds no page for what a colleague picks of the others.
        $this->open($node);
        $ours = $this->openedPage();
        \Drupal::state()->set('collaborate_test_access.options', ['c' => true]);
        $this->open($node);
        $this->saveShared(['field_choices[a]' => true]);
        \Drupal::state()->set('collaborate_test_access.options', ['c' => false]);
        $changed = $this->stored($node)->getChangedTime();
        $this
            ->stored($node)
            ->setChangedTime((int) $changed + 10)
            ->save();
        $this->saveOpened($ours, ['title[0][value]' => 'Ours', 'field_choices[a]' => true]);
        $this->assertSession()->pageTextNotContains('modified by another user');
        self::assertSame('Ours', $this->stored($node)->label());
    }

    /** Checkboxes whose user is offered none of them have no box at all. */
    public function testAPageSavesOverNoColleaguesCheckboxWhenOfferedNone(): void
    {
        $this->choices('options_buttons');
        $this->drupalLogin($this->drupalCreateUser(self::WRITER));
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Before',
            'field_choices' => ['b'],
            'changed' => time() - 1000,
        ]);
        $offered = static fn(bool $is) => \Drupal::state()->set('collaborate_test_access.options', array_fill_keys(
            ['a', 'b', 'c'],
            $is,
        ));
        $offered(false);
        $this->open($node);
        $ours = $this->openedPage();
        $offered(true);
        $this->open($node);
        $this->saveShared(['field_choices[c]' => true]);
        self::assertSame('b, c', $this->stored($node)->get('field_choices')->getString());

        $offered(false);
        $this->saveOpened($ours, ['title[0][value]' => 'Ours']);
        $this->assertSession()->pageTextContains('modified by another user');
        self::assertSame('b, c', $this->stored($node)->get('field_choices')->getString());
    }

    /** Articles with one choice, several, and a list whose rows rebuild the form. */
    private function choices(string $widget = 'options_select'): void
    {
        $choices = ['settings' => ['allowed_values' => ['a' => 'A', 'b' => 'B', 'c' => 'Option']]];
        $this->articleField('field_choice', 'list_string', $widget, $choices);
        $this->articleField('field_choices', 'list_string', $widget, ['cardinality' => -1] + $choices);
        $this->articleField('field_texts', 'string', 'string_textfield', ['cardinality' => -1]);
        $this->rebuildAll();
    }

    /** What Drupal shows and saves: a control's access is TRUE alone, what is around it is withheld by FALSE alone. */
    #[IgnoreDeprecations]
    public function testAFieldIsSharedWhenDrupalShowsItAndSavesIt(): void
    {
        $this->articleField('field_note', 'string', 'string_textfield');
        $this->rebuildAll();
        $this->drupalLogin($this->drupalCreateUser(self::WRITER));
        $shared = [];
        foreach ([true, false, null, 0, 1, 2, '', '1'] as $value) {
            foreach (['#access', '#disabled'] as $property) {
                foreach (['widget', 'control'] as $on) {
                    \Drupal::state()->set('collaborate_test_access.note', compact('on', 'property', 'value'));
                    $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Shared', 'field_note' => 'Old']);
                    $this->open($node);
                    $case = $on . ' ' . $property . ' ' . var_export($value, true);
                    $granted = [] !== $this->named('field_note', $this->grantScope()['fields']);
                    $shown = null !== $this->getSession()->getPage()->findField('field_note[0][value]');
                    $this->saveOpened($this->openedPage(), $shown ? ['field_note[0][value]' => 'New'] : []);
                    self::assertSame('New' === $this->stored($node)->get('field_note')->getString(), $granted, $case);
                    if ($granted) {
                        $shared[] = $case;
                    }
                }
            }
        }
        self::assertSame(
            [
                'widget #access true',
                'control #access true',
                'widget #disabled false',
                'control #disabled false',
                'widget #access NULL',
                'control #access NULL',
                'widget #disabled NULL',
                'control #disabled NULL',
                'widget #access 0',
                'widget #disabled 0',
                'control #disabled 0',
                'widget #access 1',
                'widget #access 2',
                "widget #access ''",
                "widget #disabled ''",
                "control #disabled ''",
                "widget #access '1'",
            ],
            $shared,
        );
    }

    private function sharesParts(NodeInterface $node): bool
    {
        $this->open($node);

        return [] !== $this->named('field_parts', $this->grantScope()['fields']);
    }

    /** A text goes from one format to another through Drupal's filter, on the page of who switches it, or not at all. */
    public function testATextIsSharedInItsOwnFormatAloneAndItsFormatIsNot(): void
    {
        // Its own module's, since Drupal 11.5.
        $modules = \Drupal::service('extension.list.module');
        $installer = \Drupal::service('module_installer');
        self::assertInstanceOf(ModuleExtensionList::class, $modules);
        self::assertInstanceOf(ModuleInstallerInterface::class, $installer);
        if ($modules->exists('text_with_summary')) {
            $installer->install(['text_with_summary']);
            $this->rebuildAll();
        }
        $this->articleField('field_story', 'text_with_summary', 'text_textarea_with_summary');
        $this->config('field.field.node.article.field_story')->set('settings.display_summary', true)->save();
        $this->rebuildAll();
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'field_story' => [
                'value' => '<p>Body</p>',
                'summary' => 'Summary',
                'format' => 'limited',
            ],
        ]);
        $this->open($node, $this->drupalCreateUser(self::WRITER));
        $fields = $this->named('field_story', $this->grantScope()['fields']);
        self::assertSame(['limited:field_story[0][summary]', 'limited:field_story[0][value]'], self::sorted($fields));
        $joined = $this->joined();
        self::assertSame(400, $this->append($joined, 'field_story[0][format]', 'value', 'full'));
        self::assertSame(400, $this->append($joined, 'full:field_story[0][value]', 'operations'));
        self::assertSame(200, $this->append($joined, 'limited:field_story[0][value]', 'operations'));
    }

    /** What a draft kept of a text before its format was the field's: written in which, nothing tells. */
    public function testADraftsTextsAndFormatsOfBeforeAreNotReplayed(): void
    {
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'body' => [
                'value' => '<p>Body</p>',
                'format' => 'basic',
            ],
        ]);
        $this->open($node, $this->drupalCreateUser(self::EDITOR));
        $id = $this->grantScope()['id'];
        $before = [
            'body[0][value]' => ['type' => 'text', 'initial' => '<p>Body</p>', 'formName' => 'body[0][value]'],
            'body[0][format]' => ['type' => 'value', 'initial' => 'basic', 'formName' => 'body[0][format]'],
        ];
        $draft = $this->journal()->join($id, $before);
        $this->journal()->append(
            $id,
            $before,
            [
                'id' => bin2hex(random_bytes(16)),
                'field' => 'body[0][format]',
                'kind' => 'value',
                'value' => 'full',
                'generation' => $draft['generation'],
                'seen' => $draft['revision'],
                'version' => 0,
            ],
            1,
            'Before',
        );

        $joined = $this->joined();
        self::assertSame(
            ['basic:body[0][value]', 'basic:body[0][value][__mode__]'],
            self::sorted($this->named('body', $joined['fields'])),
        );
        self::assertSame([], $joined['events']);
        $this->open($node);
        $this->saveShared(['title[0][value]' => 'Renamed']);
        self::assertSame('Renamed', $this->stored($node)->label());
        self::assertSame([['value' => '<p>Body</p>', 'format' => 'basic']], $this->texts($this->stored($node), 'body'));
    }

    /** Each editor's new text starts in a format of theirs. */
    public function testANewEntitysTextIsSharedByThoseWritingInItsFormat(): void
    {
        $this->drupalLogin($this->drupalCreateUser(self::EDITOR));
        $this->drupalGet('node/add/article');
        $draft = (string) $this->grantScope()['draft'];
        self::assertArrayHasKey('full:body[0][value]', $this->joinDraft()['fields']);

        $this->drupalLogin($this->drupalCreateUser(self::WRITER));
        $this->drupalGet('node/add/article', ['query' => ['draft' => $draft]]);
        $joined = $this->joinDraft();
        self::assertSame(
            ['basic:body[0][value]', 'basic:body[0][value][__mode__]'],
            self::sorted($this->named('body', $joined['fields'])),
        );
        self::assertSame([], $joined['conflicts']);
    }

    /** One whose editor adds it in a format a colleague may not use: nothing stored tells of it yet. */
    public function testAnUnsavedItemInAFormatTheEditorMayNotUseIsWithheldFromThem(): void
    {
        $this->articleField('field_texts', 'text_long', 'text_textarea', ['cardinality' => -1]);
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'field_texts' => [
                ['value' => '<p>Open</p>', 'format' => 'basic'],
            ],
        ]);
        $this->open($node, $this->drupalCreateUser(self::EDITOR));
        $joined = $this->joined();
        $member = ['alive' => true, 'order' => 2, 'recordId' => null];
        self::assertSame(200, $this->append($joined, 'field_texts[@nadded]', 'value', $member));
        self::assertSame(200, $this->append($joined, 'full:field_texts[nadded][value]', 'operations'));

        $this->open($node, $this->drupalCreateUser(self::WRITER));
        $joined = $this->joined();
        self::assertSame([], $this->named('field_texts', $joined['fields']));
        self::assertSame([], $joined['events']);
        foreach (['full:field_texts[nadded][value]', 'basic:field_texts[nadded][value]'] as $field) {
            self::assertSame(400, $this->append($joined, $field, 'operations'));
        }
    }

    /** A page that saved its text in another format leaves what colleagues wrote in the former unsaved. */
    public function testASaveInAnotherFormatSettlesNothingOfTheFormer(): void
    {
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'body' => [
                'value' => '<p>Body</p>',
                'format' => 'basic',
            ],
        ]);
        $editor = $this->drupalCreateUser(self::EDITOR);
        $this->open($node, $editor);
        self::assertSame(200, $this->append($this->joined(), 'basic:body[0][value]', 'operations'));
        $this->open($node);
        $this->saveShared(['body[0][value]' => '<p>Switched</p>', 'body[0][format]' => 'full']);
        $saved = [['value' => '<p>Switched</p>', 'format' => 'full']];
        self::assertSame($saved, $this->texts($this->stored($node), 'body'));

        $this->open($node);
        $joined = $this->joinDraft();
        self::assertSame('<p>Switched</p>', $joined['fields']['full:body[0][value]']['value']);
        self::assertSame([], $joined['conflicts']);
        $former = $this->journal()->replay(
            $this->grantScope()['id'],
            [
                'basic:body[0][value]' => ['type' => 'rich', 'initial' => '<p>Body</p>'],
            ],
            0,
        );
        self::assertCount(1, $former['events']);
        self::assertSame(-1, $former['savedRevision']);
    }

    /** Nor does one whose select had too many options for its grant, which it did not follow. */
    public function testASaveSettlesNothingOfAFieldItsGrantHadNoRoomFor(): void
    {
        $this->articleField('field_choice', 'list_string', 'options_select', [
            'settings' => ['allowed_values' => ['a' => 'A', 'b' => 'B']],
        ]);
        $this->drupalLogin($this->drupalCreateUser(self::WRITER));
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Shared', 'field_choice' => 'a']);
        $this->open($node);
        $joined = $this->joinDraft();
        $scope = $this->grantScope();
        $this->journal()->append(
            $scope['id'],
            $scope['fields'],
            [
                'id' => bin2hex(random_bytes(16)),
                'field' => 'field_choice',
                'kind' => 'value',
                'generation' => $joined['generation'],
                'seen' => $joined['revision'],
                'version' => 0,
                'value' => 'b',
            ],
            1,
            'Colleague',
        );

        \Drupal::state()->set('collaborate_test_access.options', [str_repeat('x', 300_000) => true]);
        $this->open($node);
        self::assertArrayNotHasKey('field_choice', $this->grantScope()['fields']);
        $this->saveShared(['title[0][value]' => 'Renamed']);
        self::assertSame('Renamed', $this->stored($node)->label());
        self::assertSame(
            'b',
            $this->journal()->replay($scope['id'], $scope['fields'], 0)['fields']['field_choice']['value'],
        );
    }

    /** A page that opened a text in one format, and submits it in the one it was saved in since, followed nothing of it. */
    public function testASaveInAFormatItsPageDidNotOpenSettlesNothingOfIt(): void
    {
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'body' => [
                'value' => '<p>Body</p>',
                'format' => 'basic',
            ],
        ]);
        $this->open($node, $this->drupalCreateUser(self::EDITOR));
        $opened = $this->getSession()->getPage()->getContent();
        self::assertStringContainsString('data-collaborate', $opened);
        $scope = $this->grantScope();
        // Saved elsewhere in the same second: Drupal's own check of the time does not tell.
        $stored = $this->stored($node);
        $stored
            ->set('body', ['value' => '<p>Body</p>', 'format' => 'full'])
            ->setChangedTime((int) $node->getChangedTime())
            ->save();
        $full = ['full:body[0][value]' => [
            'type' => 'rich',
            'initial' => '<p>Body</p>',
            'formName' => 'body[0][value]',
            'schema' => $scope['fields']['basic:body[0][value]']['schema'] ?? '',
        ]];
        $draft = $this->journal()->join($scope['id'], $full);
        $this->journal()->append(
            $scope['id'],
            $full,
            [
                'id' => bin2hex(random_bytes(16)),
                'field' => 'full:body[0][value]',
                'kind' => 'operations',
                'generation' => $draft['generation'],
                'seen' => $draft['revision'],
                'version' => 1,
                'operations' => [[
                    '__className' => 'InsertOperation',
                    'baseVersion' => 1,
                    'position' => ['root' => 'main', 'path' => [0, 0], 'stickiness' => 'toNone'],
                    'nodes' => [['data' => 'x']],
                    'shouldReceiveAttributes' => false,
                ]],
            ],
            1,
            'Colleague',
        );

        $this->saveShared(['body[0][value]' => '<p>Own</p>', 'body[0][format]' => 'full']);
        $field = $this->journal()->replay($scope['id'], $full, 0)['fields']['full:body[0][value]'];
        // What the colleague wrote in it is not taken for saved.
        self::assertNotSame($field['version'], $field['savedVersion'] ?? null);
        self::assertSame('<p>Body</p>', $field['saved']);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return list<string>
     */
    private static function sorted(array $fields): array
    {
        $names = array_keys($fields);
        sort($names);

        return $names;
    }

    /** The first of a node's paragraphs, or its last, is withheld from a writer: their draft shares none. */
    private function assertWithheld(NodeInterface $node): void
    {
        $this->open($node, $this->drupalCreateUser(self::EDITOR));
        self::assertArrayHasKey(FieldNames::collection('field_parts'), $this->joined()['fields']);

        $this->open($node, $this->drupalCreateUser(self::WRITER));
        self::assertSame([], $this->named('field_parts', $this->grantScope()['fields']));
        $joined = $this->joined();
        self::assertSame([], $this->named('field_parts', $joined['fields']));
        foreach (range(0, \count($node->get('field_parts')) - 1) as $delta) {
            $name = "basic:field_parts[p{$delta}][subform][field_rich][0][value]";
            self::assertSame(400, $this->append($joined, $name, 'operations'));
        }
    }

    /**
     * Adds paragraphs holding one formatted text to articles.
     *
     * @param list<string> $types
     */
    private function paragraphs(array $types = ['rich']): void
    {
        foreach ($types as $type) {
            ParagraphsType::create(['id' => $type, 'label' => $type])->save();
        }
        $this->addField('field_rich', 'text_long', 'text_textarea', [], $types);
        foreach ($types as $type) {
            $this->allow('paragraph', $type, 'field_rich');
        }
        $this->articleField('field_parts', 'entity_reference_revisions', 'paragraphs', [
            'cardinality' => -1,
            'settings' => ['target_type' => 'paragraph'],
        ]);
    }

    /**
     * Adds a field to paragraphs and their form.
     *
     * @param array<string, mixed> $storage the field storage's other values
     * @param list<string>         $types
     */
    private function addField(
        string $name,
        string $type,
        string $widget,
        array $storage = [],
        array $types = ['rich'],
    ): void {
        FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'paragraph', 'type' => $type]
        + $storage)->save();
        $displays = \Drupal::service('entity_display.repository');
        self::assertInstanceOf(EntityDisplayRepositoryInterface::class, $displays);
        foreach ($types as $bundle) {
            FieldConfig::create(['field_name' => $name, 'entity_type' => 'paragraph', 'bundle' => $bundle])->save();
            $displays->getFormDisplay('paragraph', $bundle)->setComponent($name, ['type' => $widget])->save();
        }
    }

    /**
     * Sets the formats a text field takes, every editor's by default.
     *
     * @param list<string> $formats each there is when none
     */
    private function allow(string $entity, string $bundle, string $name, array $formats = ['basic', 'limited']): void
    {
        $field = FieldConfig::loadByName($entity, $bundle, $name);
        self::assertInstanceOf(FieldConfig::class, $field);
        $field->setSetting('allowed_formats', $formats)->save();
    }

    /** @param list<array{string, string, string}> $parts each paragraph's type, and its text with its format */
    private function nodeOf(array $parts): NodeInterface
    {
        return $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Shared',
            'field_parts' => array_map(static fn(array $part): Paragraph => Paragraph::create([
                'type' => $part[0],
                'field_rich' => ['value' => "<p>{$part[1]}</p>", 'format' => $part[2]],
            ]), $parts),
        ]);
    }

    /** Opens a node's edit form as one editor. */
    private function open(NodeInterface $node, ?AccountInterface $editor = null): void
    {
        if (null !== $editor) {
            $this->drupalLogin($editor);
        }
        $this->drupalGet($node->toUrl('edit-form'));
        $form = $this->assertSession()->elementExists('css', 'form[data-collaborate]');
        /** @var array{grant: string, url: string, csrf: string} $shared */
        $shared = json_decode((string) $form->getAttribute('data-collaborate'), true, flags: \JSON_THROW_ON_ERROR);
        $this->shared = $shared;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed> those of a field of the entity
     */
    private function named(string $field, array $fields): array
    {
        return array_filter(
            $fields,
            static fn(string $name): bool => str_contains($name, $field),
            \ARRAY_FILTER_USE_KEY,
        );
    }

    /** @return list<array{value: string, format: string}> the texts of a field, each with its format */
    private function texts(NodeInterface $node, string $field): array
    {
        /** @var list<array{value: string, format: string}> $texts */
        $texts = $node->get($field)->getValue();

        return array_map(static fn(array $text): array => [
            'value' => $text['value'],
            'format' => $text['format'],
        ], $texts);
    }

    /** @return View the draft as the server answers the page joining it */
    private function joined(): array
    {
        $joined = $this->request('join');
        self::assertSame(200, $this->answered);

        /** @var View */
        return $joined;
    }

    /**
     * Sends the page's draft an edit of a field, as its script does.
     *
     * @param View $joined
     *
     * @return int the response's status
     */
    private function append(array $joined, string $field, string $kind, mixed $value = null): int
    {
        $version = $joined['fields'][$field]['version'] ?? 0;
        $edit = 'value' === $kind
            ? ['value' => $value]
            : [
                'operations' => [[
                    '__className' => 'InsertOperation',
                    'baseVersion' => $version,
                    'position' => ['root' => 'main', 'path' => [0, 0], 'stickiness' => 'toNone'],
                    'nodes' => [['data' => 'x']],
                    'shouldReceiveAttributes' => false,
                ]],
            ];
        $this->request(
            'append',
            $edit
            + [
                'id' => bin2hex(random_bytes(16)),
                'field' => $field,
                'kind' => $kind,
                'generation' => $joined['generation'],
                'seen' => $joined['revision'],
                'version' => $version,
            ],
        );

        return $this->answered;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    private function request(string $action, array $body = []): array
    {
        $driver = $this->getSession()->getDriver();
        self::assertInstanceOf(BrowserKitDriver::class, $driver);
        $client = $driver->getClient();
        self::assertInstanceOf(AbstractBrowser::class, $client);
        $client->request(
            'POST',
            str_replace('__action__', $action, $this->shared['url']),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->shared['csrf']],
            content: json_encode(['grant' => $this->shared['grant']] + $body, \JSON_THROW_ON_ERROR),
        );
        $response = $client->getInternalResponse();
        $this->answered = $response->getStatusCode();
        // @mago-expect analysis:mixed-assignment an answer, checked right below
        $answer = json_decode($response->getContent(), true);

        return \is_array($answer) ? $answer : [];
    }
}
