<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\comment\Tests\CommentTestTrait;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Core's other content entity forms: comments, menu links, terms and blocks, each with ways of its own. */
#[RunTestsInSeparateProcesses]
final class OtherFormsTest extends SharedFormTestBase
{
    use CommentTestTrait;

    protected static $modules = [
        'node',
        'comment',
        'menu_ui',
        'menu_link_content',
        'taxonomy',
        'block_content',
        'collaborate',
    ];

    public function testACommentIsPostedWithoutADraft(): void
    {
        $this->drupalCreateContentType(['type' => 'article']);
        $this->addDefaultCommentField('node', 'article');
        $node = $this->drupalCreateNode(['type' => 'article']);
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'access content',
            'access comments',
            'post comments',
            'skip comment approval',
        ]));
        $this->drupalGet($node->toUrl());

        $this->submitForm(['subject[0][value]' => 'A word', 'comment_body[0][value]' => 'Well said'], 'Save');

        $this->assertSession()->statusCodeEquals(200);
        $this->assertSession()->pageTextContains('Well said');
        $this->assertSession()->elementNotExists('css', 'form[data-collaborate]');
    }

    public function testAMenuLinkIsAddedToTheMenuItsFormWasOpenedFor(): void
    {
        $this->drupalLogin($this->drupalCreateUser(['use collaborate', 'administer menu']));
        $this->drupalGet('admin/structure/menu/manage/main/add');
        self::assertSame('main:', $this->initial('menu_parent'));

        $this->saveShared(['title[0][value]' => 'Front', 'link[0][uri]' => '<front>']);

        $links = MenuLinkContent::loadMultiple();
        self::assertSame(
            ['main'],
            array_values(array_map(static fn(MenuLinkContent $link): string => $link->getMenuName(), $links)),
        );
    }

    public function testATermSavedOnTheWayToTheListIsItsDraftsSave(): void
    {
        Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
        $term = Term::create(['vid' => 'tags', 'name' => 'Before']);
        $term->save();
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'administer taxonomy',
            'access taxonomy overview',
        ]));
        $this->drupalGet($term->toUrl('edit-form'));

        $this->saveShared(['name[0][value]' => 'After'], 'Save and go to list');

        $this->assertSession()->addressEquals('admin/structure/taxonomy/manage/tags/overview');
        $this->drupalGet($term->toUrl('edit-form'));
        $this->assertSession()->fieldValueEquals('name[0][value]', 'After');
        self::assertArrayNotHasKey('name[0][value]', $this->joinDraft()['conflicts']);
    }

    public function testABlockSavedOnTheWayToItsPlacementIsCreatedOnce(): void
    {
        BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'administer block content',
            'administer block types',
            'administer blocks',
            'access block library',
        ]));
        $this->drupalGet('block/add/basic');
        $invitation = $this->grantScope();

        $this->saveShared(['info[0][value]' => 'Drafted'], 'Save and configure');

        $blocks = BlockContent::loadMultiple();
        self::assertCount(1, $blocks);
        // The draft names the record it created: its other editors are sent to it, and create no other.
        $draft = $this->journal()->join($invitation['id'], $invitation['fields'], $invitation['requestedAt'] ?? 0.0);
        self::assertSame((string) array_key_first($blocks), $draft['recordId']);
    }
}
