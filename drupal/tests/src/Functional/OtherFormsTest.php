<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\comment\Tests\CommentTestTrait;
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
}
