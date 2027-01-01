<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** A form of what is not stored yet: every page of its draft opens at a moment, and by an editor, of its own. */
#[RunTestsInSeparateProcesses]
final class UnsavedEntityTest extends SharedFormTestBase
{
    protected static $modules = ['node', 'collaborate'];

    private const array EDITOR = [
        'use collaborate',
        'access content',
        'bypass node access',
        'administer nodes',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->drupalCreateContentType(['type' => 'article']);
        $this->drupalLogin($this->drupalCreateUser(self::EDITOR));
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
