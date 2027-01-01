<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\comment\Tests\CommentTestTrait;
use Drupal\menu_link_content\Entity\MenuLinkContent;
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
}
