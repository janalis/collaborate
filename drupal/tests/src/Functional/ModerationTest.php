<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Functional;

use Drupal\node\NodeInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Janalis\Collaborate\Draft\InvalidDraftEventException;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** A moderated node: its edit form shows its latest revision, published or not, and its save compares with that one. */
#[RunTestsInSeparateProcesses]
final class ModerationTest extends SharedFormTestBase
{
    use ContentModerationTestTrait;

    protected static $modules = ['node', 'content_moderation', 'collaborate'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->drupalCreateContentType(['type' => 'article']);
        $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
        // The edit route loads the latest revision of a type once it is moderated.
        $this->rebuildAll();
        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'edit any article content',
            'access content',
            'view any unpublished content',
            'view latest version',
            'use editorial transition create_new_draft',
            'use editorial transition publish',
        ]));
    }

    public function testAPendingRevisionIsSavedAgain(): void
    {
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Live', 'moderation_state' => 'published']);
        $node->setTitle('Pending')->set('moderation_state', 'draft')->save();
        $this->drupalGet($node->toUrl('edit-form'));
        self::assertSame('Pending', $this->initial('title[0][value]'));

        $this->saveShared(['title[0][value]' => 'Pending again']);

        $storage = $this->storage('node');
        $storage->resetCache();
        $latest = $storage->loadRevision((int) $storage->getLatestRevisionId((int) $node->id()));
        self::assertInstanceOf(NodeInterface::class, $latest);
        self::assertSame('Pending again', $latest->label());
        self::assertSame('Live', $this->stored($node)->label());
        $this->drupalGet($node->toUrl('edit-form'));
        self::assertSame([], $this->joinDraft()['conflicts']);
    }

    public function testAColleaguesPendingRevisionAndOursAreBothKept(): void
    {
        $this->articleField('field_notes', 'string', 'string_textfield');
        foreach (['draft', 'published'] as $state) {
            $node = $this->drupalCreateNode([
                'type' => 'article',
                'title' => 'Live',
                'moderation_state' => 'published',
                'changed' => time() - 1000,
            ]);
            $node
                ->setTitle('Pending')
                ->set('moderation_state', 'draft')
                ->setChangedTime(time() - 900)
                ->save();
            $this->drupalGet($node->toUrl('edit-form'));
            $ours = $this->openedPage();
            $theirs = ['title[0][value]' => 'Theirs, ' . $state, 'moderation_state[0][state]' => $state];
            $this->saveShared($theirs);
            $this->saveOpened($ours, ['field_notes[0][value]' => 'Ours, ' . $state] + $theirs);

            $this->assertSession()->pageTextNotContains('modified by another user');
            $storage = $this->storage('node');
            $storage->resetCache();
            $latest = $storage->loadRevision((int) $storage->getLatestRevisionId((int) $node->id()));
            self::assertInstanceOf(NodeInterface::class, $latest);
            self::assertSame('Theirs, ' . $state, $latest->label());
            self::assertSame('Ours, ' . $state, $latest->get('field_notes')->getString());
            self::assertSame('draft' === $state ? 'Live' : 'Theirs, published', $this->stored($node)->label());
        }
    }

    /** A transition is the user's or not: the draft carries none a control does not offer them. */
    public function testAStateIsOfferedByTheUsersTransitionsAlone(): void
    {
        $node = $this->drupalCreateNode(['type' => 'article', 'title' => 'Live', 'moderation_state' => 'draft']);
        $this->drupalGet($node->toUrl('edit-form'));
        $field = $this->grantScope()['fields']['moderation_state[0][state]'];
        self::assertSame(['draft', 'published'], $field['options'] ?? null);

        $this->drupalLogin($this->drupalCreateUser([
            'use collaborate',
            'edit any article content',
            'access content',
            'view any unpublished content',
            'view latest version',
            'use editorial transition create_new_draft',
        ]));
        $this->drupalGet($node->toUrl('edit-form'));
        $scope = $this->grantScope();
        self::assertSame(['draft'], $scope['fields']['moderation_state[0][state]']['options'] ?? null);
        $joined = $this->joinDraft();
        $this->expectException(InvalidDraftEventException::class);
        $this->journal()->append(
            $scope['id'],
            $scope['fields'],
            [
                'id' => bin2hex(random_bytes(16)),
                'field' => 'moderation_state[0][state]',
                'kind' => 'value',
                'value' => 'published',
                'generation' => $joined['generation'],
                'seen' => $joined['revision'],
                'version' => 0,
            ],
            1,
            'Writer',
        );
    }
}
