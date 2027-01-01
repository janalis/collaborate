<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\collaborate\Bridge\EntityChanges;
use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\NodeInterface;
use Janalis\Collaborate\Updates\SavedChanges;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** A node's translations: each has a draft of its own, the original's the one it had before there were any. */
#[RunTestsInSeparateProcesses]
final class TranslationTest extends SharedFormTestBase
{
    protected static $modules = ['node', 'field', 'language', 'content_translation', 'collaborate'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->drupalCreateContentType(['type' => 'article']);
        $this->articleField('field_notes', 'string', 'string_textfield', ['cardinality' => -1]);
        // One both languages share: Drupal keeps its items on the original.
        $this->articleField('field_codes', 'string', 'string_textfield', ['cardinality' => -1]);
        $codes = FieldConfig::loadByName('node', 'article', 'field_codes');
        self::assertInstanceOf(FieldConfig::class, $codes);
        $codes->setTranslatable(false);
        $codes->save();
        ConfigurableLanguage::createFromLangcode('fr')->save();
        $manager = \Drupal::service('content_translation.manager');
        self::assertInstanceOf(ContentTranslationManagerInterface::class, $manager);
        $manager->setEnabled('node', 'article', true);
        $this->rebuildAll();
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'edit any article content',
            'access content',
            'translate any entity',
            'create content translations',
            'update content translations',
        ]));
    }

    public function testEachTranslationHasADraftOfItsOwn(): void
    {
        $node = $this->node('Bonjour');

        $this->drupalGet(self::path($node));
        $english = $this->grantScope();
        self::assertSame('Hello', $this->joinDraft()['fields']['title[0][value]']['value']);
        // The id a draft had before the module told translations apart: an upgrade loses none.
        self::assertSame(hash('sha256', 'node:article:' . (string) $node->id()), $english['id']);

        $this->drupalGet('fr/' . self::path($node));
        $french = $this->joinDraft();
        self::assertNotSame($english['id'], $this->grantScope()['id']);
        self::assertSame('Bonjour', $french['fields']['title[0][value]']['value']);
        self::assertSame([], $french['conflicts']);

        $this->saveShared(['title[0][value]' => 'Salut']);
        $saved = $this->stored($node);
        self::assertSame('Salut', $saved->getTranslation('fr')->label());
        self::assertSame('Hello', $saved->label());

        // Neither page has anything to reconcile, and the original's saves too.
        $this->drupalGet('fr/' . self::path($node));
        self::assertSame([], $this->joinDraft()['conflicts']);
        $this->drupalGet(self::path($node));
        self::assertSame([], $this->joinDraft()['conflicts']);
        $this->saveShared(['title[0][value]' => 'Hi']);
        $saved = $this->stored($node);
        self::assertSame('Hi', $saved->label());
        self::assertSame('Salut', $saved->getTranslation('fr')->label());
    }

    public function testATranslationIsAddedThroughItsDraft(): void
    {
        $node = $this->node();
        $this->drupalGet(self::path($node));
        $english = $this->grantScope()['id'];
        $this->drupalGet(\sprintf('fr/node/%s/translations/add/en/fr', (string) $node->id()));
        self::assertNotSame($english, $this->grantScope()['id']);

        $this->saveShared(['title[0][value]' => 'Bonjour'], 'Save (this translation)');

        $saved = $this->stored($node);
        self::assertTrue($saved->hasTranslation('fr'));
        self::assertSame('Bonjour', $saved->getTranslation('fr')->label());
        self::assertSame('Hello', $saved->label());
        $this->drupalGet('fr/' . self::path($node));
        self::assertSame([], $this->joinDraft()['conflicts']);
    }

    public function testATranslationsItemsKeepTheKeysOfItsOwnDraft(): void
    {
        $node = $this->node('Bonjour');
        $this->drupalGet('fr/' . self::path($node));
        $this->joinDraft();
        $this->journal()->saved($this->grantScope()['id'], [
            'field_notes[__collection__]' => ['p7'],
            'field_codes[__collection__]' => ['p8'],
        ]);

        $this->drupalGet('fr/' . self::path($node));
        $this->assertSession()->fieldValueEquals('field_notes[p7][value]', 'Note');
        $this->assertSession()->fieldValueEquals('field_codes[p8][value]', 'Code');
        $this->drupalGet(self::path($node));
        $this->assertSession()->fieldValueEquals('field_notes[p0][value]', 'Note');
    }

    public function testASaveIsToldToTheDraftOfEveryTranslation(): void
    {
        $node = $this->node('Bonjour');
        $this->drupalGet(self::path($node));
        $english = $this->grantScope()['id'];
        $this->drupalGet('fr/' . self::path($node));
        $french = $this->grantScope()['id'];
        // The test's own request: what its set-up saved is told there too.
        $request = \Drupal::requestStack()->getMainRequest();
        self::assertNotNull($request);
        $request->attributes->remove('_collaborate_records_changed');

        $changes = \Drupal::service(EntityChanges::class);
        self::assertInstanceOf(EntityChanges::class, $changes);
        $changes->changed($node);

        self::assertEqualsCanonicalizing([$english, $french], SavedChanges::recordDrafts($request));
    }

    public function testAColleaguesSaveOfTheSameTranslationAndOursAreBothKept(): void
    {
        $node = $this->node('Bonjour');
        foreach (['', 'fr/'] as $prefix) {
            $this->drupalGet($prefix . self::path($node));
            $ours = $this->openedPage();
            $this->saveShared(['title[0][value]' => 'Theirs']);
            $this->saveOpened($ours, ['title[0][value]' => 'Theirs', 'field_notes[p0][value]' => 'Ours']);

            $this->assertSession()->pageTextNotContains('modified by another user');
            $saved = $this->stored($node)->getTranslation('' === $prefix ? 'en' : 'fr');
            self::assertSame('Theirs', $saved->label());
            self::assertSame('Ours', $saved->get('field_notes')->getString());
        }
    }

    /** A page Form API cached holds every translation as it was: none is written back over a colleague's. */
    public function testAnotherTranslationSavedMeanwhileIsNotReverted(): void
    {
        $node = $this->node('Bonjour');
        $this->drupalGet(self::path($node));
        $this->submitForm([], 'Add another item');
        $ours = $this->openedPage();
        $this->drupalGet('fr/' . self::path($node));
        $this->saveShared(['title[0][value]' => 'Salut']);

        $this->saveOpened($ours, ['title[0][value]' => 'Hi']);

        $this->assertSession()->pageTextContains('modified by another user');
        $saved = $this->stored($node);
        self::assertSame('Salut', $saved->getTranslation('fr')->label());
        self::assertSame('Hello', $saved->label());
    }

    private function node(?string $french = null): NodeInterface
    {
        $node = $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Hello',
            'field_notes' => ['Note'],
            'field_codes' => ['Code'],
            'changed' => time() - 1000,
        ]);
        if (null !== $french) {
            $node->addTranslation('fr', [
                'title' => $french,
                'field_notes' => ['Note'],
                'changed' => time() - 1000,
            ])->save();
        }

        return $node;
    }

    private static function path(NodeInterface $node): string
    {
        return \sprintf('node/%s/edit', (string) $node->id());
    }
}
