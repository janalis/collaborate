<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** A page older than its record, whose paragraphs a colleague saved: what the draft carries of them, and the rest. */
#[RunTestsInSeparateProcesses]
final class ParagraphsTest extends SharedFormTestBase
{
    protected static $modules = ['node', 'field', 'datetime', 'paragraphs', 'collaborate'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->drupalCreateContentType(['type' => 'article']);
        ParagraphsType::create(['id' => 'quote', 'label' => 'Quote'])->save();
        $displays = \Drupal::service('entity_display.repository');
        self::assertInstanceOf(EntityDisplayRepositoryInterface::class, $displays);
        // The second is out of the draft of an editor in another time zone; the third is not on the form.
        foreach (['field_text' => 'string', 'field_when' => 'datetime', 'field_hidden' => 'string'] as $name => $type) {
            FieldStorageConfig::create([
                'field_name' => $name,
                'entity_type' => 'paragraph',
                'type' => $type,
            ])->save();
            FieldConfig::create(['field_name' => $name, 'entity_type' => 'paragraph', 'bundle' => 'quote'])->save();
        }
        $displays
            ->getFormDisplay('paragraph', 'quote')
            ->setComponent('field_text', ['type' => 'string_textfield'])
            ->setComponent('field_when', ['type' => 'datetime_default'])
            ->save();
        $this->articleField('field_parts', 'entity_reference_revisions', 'paragraphs', [
            'cardinality' => -1,
            'settings' => ['target_type' => 'paragraph'],
        ]);
        $editor = $this->drupalCreateUser(['use collaborate', 'edit any article content', 'access content']);
        $editor->set('timezone', 'Asia/Tokyo')->save();
        $this->drupalLogin($editor);
    }

    public function testAColleaguesParagraphAndOurTitleAreBothKept(): void
    {
        $node = $this->node();
        $this->drupalGet($node->toUrl('edit-form'));
        $ours = $this->openedPage();

        $theirs = ['field_parts[p0][subform][field_text][0][value]' => 'Theirs'];
        $this->saveShared($theirs);
        $this->saveOpened($ours, ['title[0][value]' => 'Ours'] + $theirs);

        $this->assertSession()->pageTextNotContains('modified by another user');
        self::assertSame('Ours', $this->stored($node)->label());
        self::assertSame('Theirs', $this->part($node)->get('field_text')->getString());
        self::assertSame('2027-05-14T12:30:00', $this->part($node)->get('field_when')->getString());
    }

    public function testAColleaguesChangeOutOfTheDraftIsRefusedAndKept(): void
    {
        $node = $this->node();
        $this->drupalGet($node->toUrl('edit-form'));
        $ours = $this->openedPage();
        $when = 'field_parts[p0][subform][field_when][0][value]';
        self::assertArrayNotHasKey($when . '[date]', $ours->scope['fields']);
        $this->saveShared([$when . '[date]' => '2027-06-01']);
        $this->saveOpened($ours, ['title[0][value]' => 'Ours']);
        $this->assertSession()->pageTextContains('modified by another user');
        self::assertSame('2027-06-01T12:30:00', $this->part($node)->get('field_when')->getString());

        // A value no form shows, saved elsewhere.
        $node = $this->node();
        $this->drupalGet($node->toUrl('edit-form'));
        $ours = $this->openedPage();
        $part = $this->part($node);
        $part->set('field_hidden', 'Elsewhere')->setNewRevision();
        $part->save();
        $this->stored($node)->set('field_parts', [$part])->setChangedTime(time())->save();
        $this->saveOpened($ours, ['title[0][value]' => 'Ours']);
        $this->assertSession()->pageTextContains('modified by another user');
        self::assertSame('Elsewhere', $this->part($node)->get('field_hidden')->getString());
    }

    private function node(): NodeInterface
    {
        $part = Paragraph::create(['type' => 'quote', 'field_text' => 'Text', 'field_when' => '2027-05-14T12:30:00']);

        return $this->drupalCreateNode([
            'type' => 'article',
            'title' => 'Before',
            'field_parts' => [$part],
            'changed' => time() - 1000,
        ]);
    }

    private function part(NodeInterface $node): Paragraph
    {
        $this->storage('paragraph')->resetCache();
        // @mago-expect analysis:mixed-assignment a computed property, checked right below
        $part = $this->stored($node)->get('field_parts')->__get('entity');
        self::assertInstanceOf(Paragraph::class, $part);

        return $part;
    }
}
