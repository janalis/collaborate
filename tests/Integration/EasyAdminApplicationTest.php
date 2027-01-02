<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Integration;

use Janalis\Collaborate\Access\RoleDraftAccessChecker;
use Janalis\Collaborate\Bridge\Bridge;
use Janalis\Collaborate\Bridge\EasyAdmin\DraftRefreshSubscriber;
use Janalis\Collaborate\Bridge\EasyAdmin\EasyAdminFormContext;
use Janalis\Collaborate\Bridge\EasyAdmin\SaveSubscriber;
use Janalis\Collaborate\CollaborateBundle;
use Janalis\Collaborate\Command\PurgeDraftsCommand;
use Janalis\Collaborate\Controller\CursorController;
use Janalis\Collaborate\Controller\DraftController;
use Janalis\Collaborate\Controller\HubController;
use Janalis\Collaborate\Cursor\CursorEvent;
use Janalis\Collaborate\Cursor\CursorEvents;
use Janalis\Collaborate\Cursor\CursorIdentity;
use Janalis\Collaborate\Cursor\CursorPosition;
use Janalis\Collaborate\Cursor\PageGrant;
use Janalis\Collaborate\DependencyInjection\Configuration;
use Janalis\Collaborate\DependencyInjection\Section\CursorsSection;
use Janalis\Collaborate\DependencyInjection\Section\DraftsSection;
use Janalis\Collaborate\DependencyInjection\Section\HubSection;
use Janalis\Collaborate\DependencyInjection\Section\NamedMap;
use Janalis\Collaborate\DependencyInjection\Section\NotificationsSection;
use Janalis\Collaborate\DependencyInjection\Section\TopicsSection;
use Janalis\Collaborate\DependencyInjection\Section\TypesSection;
use Janalis\Collaborate\DependencyInjection\Section\UpdatesSection;
use Janalis\Collaborate\DependencyInjection\Section\WebPushSection;
use Janalis\Collaborate\Doctrine\ChangeCollector;
use Janalis\Collaborate\Doctrine\PortableSchema;
use Janalis\Collaborate\Doctrine\RecordIdentifier;
use Janalis\Collaborate\Draft\Dialect\JournalDialect;
use Janalis\Collaborate\Draft\Dialect\MySqlDialect;
use Janalis\Collaborate\Draft\DraftAccess;
use Janalis\Collaborate\Draft\DraftBusyException;
use Janalis\Collaborate\Draft\DraftJournal;
use Janalis\Collaborate\Draft\DraftLocks;
use Janalis\Collaborate\Draft\DraftSave;
use Janalis\Collaborate\Draft\DraftText;
use Janalis\Collaborate\Draft\DraftTooLargeException;
use Janalis\Collaborate\Draft\DraftValues;
use Janalis\Collaborate\Draft\DraftView;
use Janalis\Collaborate\Draft\EventValidator;
use Janalis\Collaborate\Draft\FieldDefinitions;
use Janalis\Collaborate\Draft\FieldEvents;
use Janalis\Collaborate\Draft\FieldKeyResolver;
use Janalis\Collaborate\Draft\FieldNames;
use Janalis\Collaborate\Draft\FormDraft;
use Janalis\Collaborate\Draft\JournalStore;
use Janalis\Collaborate\Draft\RecordId;
use Janalis\Collaborate\Draft\SourceHistory;
use Janalis\Collaborate\Entity\Draft;
use Janalis\Collaborate\Entity\DraftEvent;
use Janalis\Collaborate\Entity\DraftField;
use Janalis\Collaborate\Entity\DraftSourceIndex;
use Janalis\Collaborate\Form\CollaborateFormExtension;
use Janalis\Collaborate\Form\FormContextInterface;
use Janalis\Collaborate\Form\FormSchemaDescriber;
use Janalis\Collaborate\Form\OfferedChoices;
use Janalis\Collaborate\Gedmo\TranslatableFieldKeyResolver;
use Janalis\Collaborate\Gedmo\TranslationMapper;
use Janalis\Collaborate\Grant;
use Janalis\Collaborate\Hub\Admission;
use Janalis\Collaborate\Hub\HubGuard;
use Janalis\Collaborate\Hub\HubPublisher;
use Janalis\Collaborate\Hub\HubSession;
use Janalis\Collaborate\Hub\HubSessions;
use Janalis\Collaborate\Hub\Notice;
use Janalis\Collaborate\Hub\RenewSubscriber;
use Janalis\Collaborate\Hub\Topics;
use Janalis\Collaborate\Hub\Transport\Mercure\MercureTransport;
use Janalis\Collaborate\Hub\Transport\PublishFailedException;
use Janalis\Collaborate\Hub\Transport\Subscription;
use Janalis\Collaborate\Identity\SecurityCollaboratorProvider;
use Janalis\Collaborate\Security\Collaborator;
use Janalis\Collaborate\Security\SymfonyCurrentUser;
use Janalis\Collaborate\Tests\Application\EasyAdmin\EasyAdminKernel;
use Janalis\Collaborate\Tests\Application\Shared\Entity\Article;
use Janalis\Collaborate\Tests\Application\Shared\Entity\Category;
use Janalis\Collaborate\Tests\Application\Shared\Entity\Tag;
use Janalis\Collaborate\Twig\CollaborateExtension;
use Janalis\Collaborate\Updates\SavedChanges;
use Janalis\Collaborate\Updates\UpdatesSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

/** The bundle in an EasyAdmin application: its adapter is the form context, and saved lists refresh. */
#[CoversClass(RoleDraftAccessChecker::class)]
#[CoversClass(CollaborateBundle::class)]
#[CoversClass(Bridge::class)]
#[CoversClass(Configuration::class)]
#[CoversClass(CursorsSection::class)]
#[CoversClass(DraftsSection::class)]
#[CoversClass(HubSection::class)]
#[CoversClass(NamedMap::class)]
#[CoversClass(NotificationsSection::class)]
#[CoversClass(TopicsSection::class)]
#[CoversClass(TypesSection::class)]
#[CoversClass(UpdatesSection::class)]
#[CoversClass(WebPushSection::class)]
#[CoversClass(PurgeDraftsCommand::class)]
#[CoversClass(CursorController::class)]
#[CoversClass(DraftController::class)]
#[CoversClass(HubController::class)]
#[CoversClass(CursorEvent::class)]
#[CoversClass(CursorPosition::class)]
#[CoversClass(PageGrant::class)]
#[CoversClass(ChangeCollector::class)]
#[CoversClass(RecordIdentifier::class)]
#[CoversClass(DraftAccess::class)]
#[CoversClass(DraftJournal::class)]
#[CoversClass(DraftValues::class)]
#[CoversClass(EventValidator::class)]
#[CoversClass(FieldEvents::class)]
#[CoversClass(SourceHistory::class)]
#[CoversClass(FieldDefinitions::class)]
#[CoversClass(DraftSave::class)]
#[CoversClass(DraftText::class)]
#[CoversClass(FieldKeyResolver::class)]
#[CoversClass(DraftRefreshSubscriber::class)]
#[CoversClass(EasyAdminFormContext::class)]
#[CoversClass(SaveSubscriber::class)]
#[CoversClass(UpdatesSubscriber::class)]
#[CoversClass(Draft::class)]
#[CoversClass(DraftEvent::class)]
#[CoversClass(DraftField::class)]
#[CoversClass(DraftSourceIndex::class)]
#[CoversClass(CollaborateFormExtension::class)]
#[CoversClass(FormSchemaDescriber::class)]
#[CoversClass(OfferedChoices::class)]
#[CoversClass(TranslatableFieldKeyResolver::class)]
#[CoversClass(TranslationMapper::class)]
#[CoversClass(Grant::class)]
#[CoversClass(Admission::class)]
#[CoversClass(HubGuard::class)]
#[CoversClass(HubPublisher::class)]
#[CoversClass(RenewSubscriber::class)]
#[CoversClass(Topics::class)]
#[CoversClass(SecurityCollaboratorProvider::class)]
#[CoversClass(CollaborateExtension::class)]
#[UsesClass(Notice::class)]
#[UsesClass(HubSessions::class)]
#[UsesClass(CursorEvents::class)]
#[UsesClass(CursorIdentity::class)]
#[UsesClass(HubSession::class)]
#[UsesClass(MercureTransport::class)]
#[UsesClass(Subscription::class)]
#[UsesClass(PublishFailedException::class)]
#[UsesClass(SymfonyCurrentUser::class)]
#[UsesClass(FormDraft::class)]
#[UsesClass(JournalDialect::class)]
#[UsesClass(MySqlDialect::class)]
#[UsesClass(PortableSchema::class)]
#[UsesClass(RecordId::class)]
#[UsesClass(DraftLocks::class)]
#[CoversClass(DraftView::class)]
#[CoversClass(JournalStore::class)]
#[CoversClass(DraftBusyException::class)]
#[CoversClass(DraftTooLargeException::class)]
#[UsesClass(FieldNames::class)]
#[UsesClass(Collaborator::class)]
#[UsesClass(SavedChanges::class)]
final class EasyAdminApplicationTest extends CollaborationTestCase
{
    protected static function kernel(): string
    {
        return EasyAdminKernel::class;
    }

    protected static function bridge(): string
    {
        return 'easyadmin';
    }

    protected function formName(): string
    {
        return 'Article';
    }

    protected function editUrl(int $id): string
    {
        return \sprintf('/admin/article/%d/edit', $id);
    }

    protected function newUrl(): string
    {
        return '/admin/article/new';
    }

    protected function saveButton(bool $new): string
    {
        return $new ? 'Create' : 'Save changes';
    }

    public function testTheEasyAdminAdapterIsWired(): void
    {
        $container = static::getContainer();
        // `auto`, with EasyAdmin registered.
        self::assertSame('easyadmin', $container->getParameter('collaborate.bridge'));
        self::assertSame(Bridge::EasyAdmin->regions(), $container->getParameter('collaborate.cursors.regions'));
        self::assertInstanceOf(EasyAdminFormContext::class, $container->get(FormContextInterface::class));
        foreach ([
            DraftRefreshSubscriber::class,
            SaveSubscriber::class,
            ChangeCollector::class,
            UpdatesSubscriber::class,
        ] as $service) {
            self::assertTrue($container->has($service), $service);
        }
    }

    /** Radios list their choices, an autocomplete the one it holds: a colleague may pick another. */
    public function testADraftTakesOnlyTheChoicesAPageListsInFull(): void
    {
        $this->signIn('alice');
        $configuration = self::configuration($this->open($this->editUrl($this->article())));
        $schema = ['fields' => self::schema($configuration['grant'])];
        self::assertSame(['', 'everyone', 'members'], Arrays::field($schema, 'Article[audience]')['options'] ?? null);
        self::assertArrayNotHasKey('options', Arrays::field($schema, 'Article[category][autocomplete]'));

        $state = $this->draft($configuration, 'join');
        $pick = static fn(string $value): array => [
            'id' => bin2hex(random_bytes(16)),
            'field' => 'Article[audience]',
            'kind' => 'value',
            'version' => 0,
            'generation' => $state['generation'],
            'seen' => $state['revision'],
            'value' => $value,
        ];
        $this->draft($configuration, 'append', $pick('administrators'), 400);
        $this->draft($configuration, 'append', $pick('members'));
    }

    public function testASaveAnnouncesTheSavedViewsItChanged(): void
    {
        $id = $this->article('Listed');
        $this->signIn('alice');
        $page = $this->open($this->editUrl($id));
        $state = $this->draft(self::configuration($page), 'join');
        $this->save($page, ['Article[title]' => 'Listed and renamed'], $state);
        self::assertResponseRedirects();

        $updates = self::on($this->published(), 'urn:collaborate:updates');
        self::assertCount(1, $updates);
        self::assertSame('updates', $updates[0]['channel']);
        self::assertSame('saved', $updates[0]['kind']);
        // The saved class and the classes one association away, by EasyAdmin entity name.
        self::assertSame(['Article', 'Category', 'Tag'], $updates[0]['entities']);
        self::assertTrue(class_exists(Tag::class) && class_exists(Article::class) && class_exists(Category::class));

        // The index page lists the new title, for the refresh to show.
        self::assertSelectorTextContains('body', 'Listed and renamed', $this->client->followRedirect()->html());
    }

    public function testAPageOutsideAnEditFormSharesNoDraft(): void
    {
        $this->signIn('alice');
        $page = $this->open('/admin/article');

        self::assertCount(1, $page->filter('[data-collaborate-layer][data-updates="true"]'));
        self::assertCount(0, $page->filter('form[data-collaborate]'));
        self::assertStringContainsString('ea-index-Article', (string) $page->filter('body')->attr('class'));
    }
}
