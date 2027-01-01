<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\TermInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * An editor saves the page they had open while a colleague saved: Drupal refuses it unless everything the
 * colleague changed is in the draft both share.
 */
#[RunTestsInSeparateProcesses]
final class ConcurrentSaveTest extends SharedFormTestBase
{
    private const string REFUSED = 'modified by another user';

    protected static $modules = ['node', 'field', 'taxonomy', 'collaborate'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->drupalCreateContentType(['type' => 'article']);
        $this->articleField('field_notes', 'string', 'string_textfield', ['cardinality' => -1]);
        // On the form, and out of the draft: a name the configuration holds sensitive.
        $this->articleField('api_key', 'string', 'string_textfield');
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'administer taxonomy',
            'edit any article content',
            'access content',
        ]));
    }

    public function testAColleaguesSaveAndOursAreBothKept(): void
    {
        $node = $this->node();
        $this->drupalGet($node->toUrl('edit-form'));
        $ours = $this->openedPage();

        $this->saveShared(['title[0][value]' => 'Theirs']);
        $this->saveOpened($ours, ['title[0][value]' => 'Theirs', 'field_notes[p0][value]' => 'Ours']);

        $this->assertSession()->pageTextNotContains(self::REFUSED);
        $saved = $this->stored($node);
        self::assertSame('Theirs', $saved->label());
        self::assertSame('Ours', $saved->get('field_notes')->getString());
        self::assertSame('Key', $saved->get('api_key')->getString());
        $this->drupalGet($node->toUrl('edit-form'));
        self::assertSame([], $this->joinDraft()['conflicts']);
    }

    /** The form and its entity come from Form API's cache once a button rebuilt it, as old as the page. */
    public function testAPageRebuiltBeforeTheColleaguesSaveIsSavedOnTheStoredEntity(): void
    {
        $node = $this->node();
        $this->drupalGet($node->toUrl('edit-form'));
        $this->submitForm([], 'Add another item');
        $ours = $this->openedPage();

        $this->drupalGet($node->toUrl('edit-form'));
        $this->saveShared(['title[0][value]' => 'Theirs', 'revision' => true]);
        $theirs = $this->stored($node)->getRevisionId();
        $this->saveOpened($ours, [
            'title[0][value]' => 'Theirs',
            'field_notes[p0][value]' => 'Ours',
            'revision' => false,
        ]);

        $this->assertSession()->pageTextNotContains(self::REFUSED);
        $saved = $this->stored($node);
        self::assertSame('Theirs', $saved->label());
        self::assertSame('Ours', $saved->get('field_notes')->getString());
        self::assertSame($theirs, $saved->getRevisionId());
    }

    public function testAColleaguesChangeOutOfTheDraftIsRefusedAndKept(): void
    {
        $node = $this->node();
        $this->drupalGet($node->toUrl('edit-form'));
        $ours = $this->openedPage();

        $this->saveShared(['title[0][value]' => 'Theirs', 'api_key[0][value]' => 'Their key']);
        $this->saveOpened($ours, ['title[0][value]' => 'Theirs', 'field_notes[p0][value]' => 'Ours']);

        $this->assertSession()->pageTextContains(self::REFUSED);
        $saved = $this->stored($node);
        self::assertSame('Their key', $saved->get('api_key')->getString());
        self::assertSame('Note', $saved->get('field_notes')->getString());

        // The page shown again still holds the former key: saving it once more is no way around.
        $again = $this->openedPage();
        $this->saveOpened($again, ['title[0][value]' => 'Theirs', 'field_notes[p0][value]' => 'Ours']);
        $this->assertSession()->pageTextContains(self::REFUSED);
        self::assertSame('Their key', $this->stored($node)->get('api_key')->getString());
    }

    public function testASaveOutsideCollaborateIsStillAConflict(): void
    {
        $node = $this->node();
        $this->drupalGet($node->toUrl('edit-form'));
        $ours = $this->openedPage();

        // A field the draft carries: its own review.
        $this->stored($node)->setTitle('Elsewhere')->save();
        $this->saveOpened($ours, ['field_notes[p0][value]' => 'Ours']);
        $saved = $this->stored($node);
        self::assertSame('Elsewhere', $saved->label());
        self::assertSame('Note', $saved->get('field_notes')->getString());

        // One it does not, which the form does not even show: Drupal's refusal.
        $node = $this->node();
        $this->drupalGet($node->toUrl('edit-form'));
        $ours = $this->openedPage();
        $this->stored($node)->set('promote', !$node->isPromoted())->save();
        $this->saveOpened($ours, ['field_notes[p0][value]' => 'Ours']);
        $this->assertSession()->pageTextContains(self::REFUSED);
        self::assertSame('Note', $this->stored($node)->get('field_notes')->getString());
    }

    public function testAPageThatDoesNotProveWhatItLoadedIsRefused(): void
    {
        $node = $this->node();
        $this->drupalGet($node->toUrl('edit-form'));
        $ours = $this->openedPage();
        $this->saveShared(['title[0][value]' => 'Theirs']);

        foreach (['', 'forged'] as $loaded) {
            $this->saveOpened($ours, ['title[0][value]' => 'Theirs', '_collaborate_loaded' => $loaded]);
            $this->assertSession()->pageTextContains(self::REFUSED);
        }
    }

    /** A term's form posts no stamp. */
    public function testATermsSavesAreBothKept(): void
    {
        Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
        FieldStorageConfig::create([
            'field_name' => 'api_key',
            'entity_type' => 'taxonomy_term',
            'type' => 'string',
        ])->save();
        FieldConfig::create(['field_name' => 'api_key', 'entity_type' => 'taxonomy_term', 'bundle' => 'tags'])->save();
        $displays = \Drupal::service('entity_display.repository');
        self::assertInstanceOf(EntityDisplayRepositoryInterface::class, $displays);
        $displays
            ->getFormDisplay('taxonomy_term', 'tags')
            ->setComponent('api_key', ['type' => 'string_textfield'])
            ->save();
        $term = Term::create([
            'vid' => 'tags',
            'name' => 'Before',
            'api_key' => 'Key',
            'changed' => time() - 1000,
        ]);
        $term->save();
        $this->drupalGet($term->toUrl('edit-form'));
        $ours = $this->openedPage();

        $this->saveShared(['name[0][value]' => 'Theirs']);
        $this->saveOpened($ours, ['name[0][value]' => 'Theirs', 'weight' => '4']);

        $this->assertSession()->pageTextNotContains(self::REFUSED);
        $saved = $this->storage('taxonomy_term')->loadUnchanged((int) $term->id());
        self::assertInstanceOf(TermInterface::class, $saved);
        self::assertSame('Theirs', $saved->label());
        self::assertSame('4', $saved->get('weight')->getString());

        // Drupal would save over what a colleague changed out of the draft: the module refuses it.
        $this->drupalGet($term->toUrl('edit-form'));
        $ours = $this->openedPage();
        $this->storage('taxonomy_term')->resetCache();
        $saved
            ->set('api_key', 'Their key')
            ->setChangedTime(time() + 1)
            ->save();
        $this->saveOpened($ours, ['weight' => '5']);

        $this->assertSession()->pageTextContains(self::REFUSED);
        $saved = $this->storage('taxonomy_term')->loadUnchanged((int) $term->id());
        self::assertInstanceOf(TermInterface::class, $saved);
        self::assertSame('Their key', $saved->get('api_key')->getString());
        self::assertSame('4', $saved->get('weight')->getString());
    }

    private function node(): NodeInterface
    {
        return $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Before',
            'field_notes' => ['Note'],
            'api_key' => 'Key',
            'changed' => time() - 1000,
        ]);
    }
}
