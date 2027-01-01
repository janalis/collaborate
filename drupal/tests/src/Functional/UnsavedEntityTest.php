<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\collaborate\Bridge\LoadedRecord;
use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** A form of what is not stored yet: every page of its draft opens at a moment, and by an editor, of its own. */
#[RunTestsInSeparateProcesses]
final class UnsavedEntityTest extends SharedFormTestBase
{
    protected static $modules = [
        'node',
        'field',
        'options',
        'datetime',
        'language',
        'content_translation',
        'collaborate',
    ];

    private const array EDITOR = [
        'use collaborate',
        'access content',
        'bypass node access',
        'administer nodes',
        'translate any entity',
        'create content translations',
        'update content translations',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->drupalCreateContentType(['type' => 'article']);
        $this->drupalLogin($this->drupalCreateUser(self::EDITOR));
    }

    /** The page's script opens the form again before each save: seconds later, its dates are others. */
    public function testADefaultDateRelativeToNowIsTheOneItsDraftStartedWith(): void
    {
        $this->relativeDate();
        $this->drupalGet('node/add/article');
        $draft = $this->draftKey();
        $this->joinDraft();
        $first = $this->shown('field_due[0][value][time]');
        sleep(2);

        $this->openDraft($draft);
        self::assertSame($first, $this->initial('field_due[0][value][time]'));
        self::assertSame([], $this->joinDraft()['conflicts']);
        $this->saveShared(['title[0][value]' => 'Due']);
        self::assertNotFalse($this->drupalGetNodeByTitle('Due'));
    }

    public function testAnInvitedEditorsOwnDefaultsAreNoConflict(): void
    {
        $this->drupalGet('node/add/article');
        $draft = $this->draftKey();
        $author = $this->shown('uid[0][target_id]');
        $this->joinDraft();

        $this->drupalLogin($this->drupalCreateUser(self::EDITOR));
        sleep(1);
        $this->openDraft($draft);
        self::assertSame($author, $this->initial('uid[0][target_id]'));
        self::assertSame([], $this->joinDraft()['conflicts']);
    }

    public function testATranslationBeingAddedKeepsItsPresentTimeOutOfItsDraft(): void
    {
        $this->french();
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Hello', 'created' => 1_700_000_000]);
        $add = \sprintf('fr/node/%s/translations/add/en/fr', (string) $node->id());
        $this->drupalGet($add);
        $this->joinDraft();
        sleep(2);

        $this->drupalGet($add);
        $this->assertSession()->fieldValueNotEquals('created[0][value][time]', '');
        self::assertArrayNotHasKey('created[0][value][time]', $this->grantScope()['fields']);
        self::assertSame([], $this->joinDraft()['conflicts']);
        $this->saveShared(['title[0][value]' => 'Bonjour'], 'Save (this translation)');

        self::assertTrue($this->stored($node)->hasTranslation('fr'));
        $this->drupalGet(\sprintf('fr/node/%s/edit', (string) $node->id()));
        self::assertArrayHasKey('created[0][value][time]', $this->grantScope()['fields']);
        self::assertSame([], $this->joinDraft()['conflicts']);
    }

    /** The address of the form, which its script refreshes the grant from and its Save posts to, names one draft. */
    public function testAnInvitedEditorSavesTheDraftTheInvitationNames(): void
    {
        $this->drupalGet('node/add/article', ['query' => ['destination' => '/node']]);
        $draft = $this->draftKey();
        self::assertSame(['destination' => '/node', 'draft' => $draft], $this->actionQuery());

        $this->openDraft($draft);
        $invited = $this->drupalCreateUser(self::EDITOR);
        $this->drupalLogin($invited);
        $this->openDraft($draft);
        // The grant is the invited editor's own, not one of a page Drupal kept for the same permissions.
        self::assertSame((int) $invited->id(), $this->grantScope()['userId']);
        self::assertSame(['draft' => $draft], $this->actionQuery());
        $this->drupalGet('node/add/article', ['query' => $this->actionQuery()]);
        self::assertSame($draft, $this->draftKey());
        $this->saveShared(['title[0][value]' => 'Invited']);
        self::assertNotFalse($this->drupalGetNodeByTitle('Invited'));
    }

    /** Choices and decimals start from the draft as the record's do, and are saved as it reads them. */
    public function testAnInvitedEditorSavesTheChoicesOfTheDraft(): void
    {
        $this->choices();
        $this->drupalGet('node/add/article');
        $draft = $this->draftKey();
        $this->joinDraft();

        $this->drupalLogin($this->drupalCreateUser(self::EDITOR));
        $this->openDraft($draft);
        self::assertSame('1.5', $this->initial('field_price[0][value]'));
        self::assertSame(['1', '3'], $this->initial('field_many[]'));
        self::assertSame([], $this->joinDraft()['conflicts']);
        $this->saveShared([
            'title[0][value]' => 'Chosen',
            'field_price[0][value]' => '2.50',
            'field_many' => ['2'],
            'field_one' => '3',
        ]);

        $node = $this->drupalGetNodeByTitle('Chosen');
        self::assertInstanceOf(NodeInterface::class, $node);
        self::assertSame('2', $node->get('field_many')->getString());
        $this->drupalGet($node->toUrl('edit-form'));
        self::assertSame('2.5', $this->initial('field_price[0][value]'));
        self::assertSame([], $this->joinDraft()['conflicts']);
    }

    /** A page of a translation not stored yet proves nothing of a record; the next one does, its present time in. */
    public function testATranslationsChoicesAreSavedFromItsFirstPageOn(): void
    {
        $this->choices();
        $this->french();
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Hello', 'created' => 1_700_000_000]);
        $add = \sprintf('fr/node/%s/translations/add/en/fr', (string) $node->id());
        $this->drupalGet($add);
        $this->assertSession()->hiddenFieldValueEquals(LoadedRecord::CONTROL, '');
        $late = $this->openedPage();
        self::assertSame([], $this->joinDraft()['conflicts']);
        $this->saveShared([
            'title[0][value]' => 'Bonjour',
            'field_price[0][value]' => '2.50',
            'field_many' => ['2'],
        ], 'Save (this translation)');
        $french = $this->stored($node)->getTranslation('fr');
        self::assertSame('Bonjour', $french->label());

        // A page that adds it once more saves nothing over it.
        $this->saveOpened($late, ['title[0][value]' => 'Encore'], 'Save (this translation)');
        self::assertSame('Bonjour', $this->stored($node)->getTranslation('fr')->label());

        $french->setChangedTime(time() - 1000)->save();
        $this->drupalGet(\sprintf('fr/node/%s/edit', (string) $node->id()));
        self::assertSame([], $this->joinDraft()['conflicts']);
        $ours = $this->openedPage();
        $theirs = ['field_price[0][value]' => '3.5', 'created[0][value][time]' => '10:20:30'];
        $this->saveShared($theirs, 'Save (this translation)');
        $this->saveOpened($ours, ['field_many' => ['3']] + $theirs, 'Save (this translation)');
        $this->assertSession()->pageTextNotContains('modified by another user');
        $french = $this->stored($node)->getTranslation('fr');
        self::assertSame('3', $french->get('field_many')->getString());
        $this->drupalGet(\sprintf('fr/node/%s/edit', (string) $node->id()));
        $this->assertSession()->fieldValueEquals('created[0][value][time]', '10:20:30');
        self::assertSame('3.5', $this->initial('field_price[0][value]'));
    }

    private function choices(): void
    {
        $values = ['settings' => ['allowed_values' => [1 => 'One', 2 => 'Two', 3 => 'Three']]];
        $this->articleField('field_one', 'list_integer', 'options_select', $values);
        $this->articleField('field_many', 'list_integer', 'options_select', ['cardinality' => -1] + $values, [
            'default_value' => [['value' => 1], ['value' => 3]],
        ]);
        $this->articleField('field_price', 'decimal', 'number', [], ['default_value' => [['value' => '1.50']]]);
    }

    private function french(): void
    {
        ConfigurableLanguage::createFromLangcode('fr')->save();
        $manager = \Drupal::service('content_translation.manager');
        self::assertInstanceOf(ContentTranslationManagerInterface::class, $manager);
        $manager->setEnabled('node', 'article', true);
        $this->rebuildAll();
    }

    private function relativeDate(): void
    {
        FieldStorageConfig::create([
            'field_name' => 'field_due',
            'entity_type' => 'node',
            'type' => 'datetime',
            'settings' => ['datetime_type' => 'datetime'],
        ])->save();
        FieldConfig::create([
            'field_name' => 'field_due',
            'entity_type' => 'node',
            'bundle' => 'article',
            'default_value' => [['default_date_type' => 'relative', 'default_date' => '+7 days']],
        ])->save();
        $displays = \Drupal::service('entity_display.repository');
        self::assertInstanceOf(EntityDisplayRepositoryInterface::class, $displays);
        $displays->getFormDisplay('node', 'article')->setComponent('field_due', ['type' => 'datetime_default'])->save();
    }

    /** What a control of the page shows. */
    private function shown(string $name): string
    {
        $value = $this->getSession()->getPage()->findField($name)?->getValue();
        self::assertIsString($value);

        return $value;
    }

    private function draftKey(): string
    {
        return (string) $this->grantScope()['draft'];
    }

    private function openDraft(string $draft): void
    {
        $this->drupalGet('node/add/article', ['query' => ['draft' => $draft]]);
    }

    /** @return array<array-key, mixed> the query of the address the page's form posts to */
    private function actionQuery(): array
    {
        $form = $this->assertSession()->elementExists('css', 'form[data-collaborate]');
        $query = [];
        parse_str((string) parse_url((string) $form->getAttribute('action'), \PHP_URL_QUERY), $query);

        return $query;
    }
}
