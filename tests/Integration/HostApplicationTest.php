<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Integration;

use Janalis\Collaborate\Access\RoleDraftAccessChecker;
use Janalis\Collaborate\Bridge\Bridge;
use Janalis\Collaborate\CollaborateBundle;
use Janalis\Collaborate\Controller\CursorController;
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
use Janalis\Collaborate\Draft\DraftJournal;
use Janalis\Collaborate\Draft\DraftLocks;
use Janalis\Collaborate\Draft\DraftSave;
use Janalis\Collaborate\Draft\DraftValues;
use Janalis\Collaborate\Draft\DraftView;
use Janalis\Collaborate\Draft\EventValidator;
use Janalis\Collaborate\Draft\FieldDefinitions;
use Janalis\Collaborate\Draft\FieldEvents;
use Janalis\Collaborate\Draft\FieldNames;
use Janalis\Collaborate\Draft\FormDraft;
use Janalis\Collaborate\Draft\JournalStore;
use Janalis\Collaborate\Draft\RecordId;
use Janalis\Collaborate\Draft\SourceHistory;
use Janalis\Collaborate\Form\CollaborateFormExtension;
use Janalis\Collaborate\Form\FormSchemaDescriber;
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
use Janalis\Collaborate\Notification\NotificationAccess;
use Janalis\Collaborate\Notification\NotificationCatalog;
use Janalis\Collaborate\Notification\NotificationRepository;
use Janalis\Collaborate\Notification\Push\OnlineRecipients;
use Janalis\Collaborate\Notification\Push\PushDispatcher;
use Janalis\Collaborate\Notification\Push\PushPayload;
use Janalis\Collaborate\Notification\Push\PushSubscriptions;
use Janalis\Collaborate\Security\Collaborator;
use Janalis\Collaborate\Security\SymfonyCurrentUser;
use Janalis\Collaborate\Tests\Application\Host\HostKernel;
use Janalis\Collaborate\Tests\Application\Host\HostPlaces;
use Janalis\Collaborate\Twig\CollaborateExtension;
use Janalis\Collaborate\Twig\NotificationRuntime;
use Janalis\Collaborate\Updates\UpdatesSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The bundle in an application whose pages are no forms: a library of folders, each the place of its pages
 * whatever their address or view, with every cursor option on and drafts off.
 */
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
#[CoversClass(CursorController::class)]
#[CoversClass(HubController::class)]
#[CoversClass(CursorEvent::class)]
#[CoversClass(CursorPosition::class)]
#[CoversClass(PageGrant::class)]
#[CoversClass(ChangeCollector::class)]
#[CoversClass(DraftAccess::class)]
#[CoversClass(CollaborateFormExtension::class)]
#[CoversClass(FormSchemaDescriber::class)]
#[CoversClass(Grant::class)]
#[CoversClass(Admission::class)]
#[CoversClass(HubGuard::class)]
#[CoversClass(HubPublisher::class)]
#[CoversClass(RenewSubscriber::class)]
#[CoversClass(Topics::class)]
#[CoversClass(SecurityCollaboratorProvider::class)]
#[CoversClass(CollaborateExtension::class)]
// Built by the container whatever the options, and idle with drafts and saved views off.
#[UsesClass(RecordIdentifier::class)]
#[UsesClass(DraftJournal::class)]
#[UsesClass(DraftValues::class)]
#[UsesClass(EventValidator::class)]
#[UsesClass(FieldEvents::class)]
#[UsesClass(SourceHistory::class)]
#[UsesClass(FieldDefinitions::class)]
#[UsesClass(DraftSave::class)]
#[UsesClass(UpdatesSubscriber::class)]
#[UsesClass(NotificationAccess::class)]
#[UsesClass(NotificationCatalog::class)]
#[UsesClass(NotificationRepository::class)]
#[UsesClass(OnlineRecipients::class)]
#[UsesClass(PushDispatcher::class)]
#[UsesClass(PushPayload::class)]
#[UsesClass(PushSubscriptions::class)]
#[UsesClass(NotificationRuntime::class)]
#[UsesClass(\Janalis\Collaborate\Notification\Notifier::class)]
#[UsesClass(\Janalis\Collaborate\Notification\Preferences::class)]
#[UsesClass(\Janalis\Collaborate\Notification\Push\PushEndpoints::class)]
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
#[UsesClass(DraftView::class)]
#[UsesClass(JournalStore::class)]
#[UsesClass(FieldNames::class)]
#[UsesClass(Collaborator::class)]
final class HostApplicationTest extends ApplicationTestCase
{
    private const array EVENT = [
        'clientId' => '12345678-1234-1234',
        'sequence' => 1,
        'kind' => 'move',
        'style' => 'mac',
        'anchor' => ['selector' => 'tr[data-key="music-1"] > td.name', 'region' => 'listing', 'x' => 0.5, 'y' => 0.5],
    ];

    protected static function kernel(): string
    {
        return HostKernel::class;
    }

    protected function editUrl(int $id): string
    {
        throw new \LogicException('The library edits no record.');
    }

    protected function newUrl(): string
    {
        throw new \LogicException('The library edits no record.');
    }

    protected function saveButton(bool $new): string
    {
        throw new \LogicException('The library edits no record.');
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->places()->revoke('music', false);
        $this->signIn('alice');
    }

    #[\Override]
    protected function tearDown(): void
    {
        // The folder revoked is a file the other applications of the host read: none is left revoked.
        $this->places()->revoke('music', false);
        parent::tearDown();
    }

    public function testTheLayerCarriesAPlaceGrantAndTheHostsOptions(): void
    {
        $layer = self::layer($this->open('/admin/library/music'));
        $parts = explode('.', $layer['grant']);
        self::assertCount(6, $parts);
        self::assertSame('15', $parts[0]);
        self::assertSame(
            ['library', 'music'],
            json_decode((string) base64_decode(strtr($parts[4], '-_', '+/'), true), true, flags: \JSON_THROW_ON_ERROR),
        );
        self::assertNotNull($layer['events']);
        self::assertFalse($layer['updates']);
        $config = $layer['config'];
        self::assertSame(HostKernel::COLORS, $config['colors']);
        self::assertSame('data-key', $config['keyAttribute']);
        self::assertSame('#listing', $config['keyScope']);
        self::assertSame(['data-action', 'name', 'id'], $config['anchorAttributes']);
        self::assertSame(['modal'], $config['caretRegions']);
        self::assertSame(
            ['share' => ['where' => 'in the sharing of %name%', 'line' => 'Also sharing: %names%.']],
            $config['popups'],
        );
        self::assertSame(5000, $config['idle']);
        self::assertSame('.pane', $config['edges']);
        self::assertSame('menu', $config['presence']);
        foreach (['markers', 'topLayer', 'distinctColors', 'silentAlone', 'shareStream', 'anchorClasses'] as $flag) {
            self::assertTrue($config[$flag], $flag);
        }
        self::assertIsArray($config['messages']);
        self::assertSame('Show pointers', $config['messages']['showPointers']);
        self::assertSame('%name% is %place%', $config['messages']['is']);
    }

    public function testAFolderIsOneRoomWhateverItsAddressAndView(): void
    {
        $room = static fn(Crawler $page): string => explode('.', self::layer($page)['grant'])[3];
        $library = $room($this->open('/admin/library/music'));
        self::assertSame($library, $room($this->open('/admin/homes/alice/music')));
        self::assertSame($library, $room($this->open('/admin/library/music?view=tiles')));
        self::assertNotSame($library, $room($this->open('/admin/library/films')));
        // The listing a page loads in place of its own enters the same room.
        $listing = $this->open('/admin/library/music/listing')->filter('[data-collaborate-grant]');
        self::assertSame($library, explode('.', (string) $listing->attr('data-collaborate-grant'))[3]);
    }

    public function testAPageAndItsEventsAreAdmittedAndAPopupIsToldPrivately(): void
    {
        $layer = self::layer($this->open('/admin/library/music'));
        $session = $this->post($layer['session'], $layer['csrf'], ['grant' => $layer['grant']]);
        $topics = Arrays::array($session['topics']);
        self::assertIsString($topics[0] ?? null);
        $topic = $topics[0];
        $popup = ['kind' => 'share', 'key' => 'music-2'];
        self::assertIsString($layer['events']);
        $this->post(
            $layer['events'],
            $layer['csrf'],
            ['grant' => $layer['grant'], ...self::EVENT, 'popup' => $popup],
            204,
        );
        [$event] = self::on($this->published(), $topic);
        self::assertSame($popup, $event['popup']);
        self::assertSame(self::EVENT['anchor'], $event['anchor']);
        self::assertSame('Alice', $event['label']);
        self::assertContains($event['color'], HostKernel::COLORS);
    }

    public function testAnEventOutsideTheHostsRegionsOrPopupsIsRefused(): void
    {
        $layer = self::layer($this->open('/admin/library/music'));
        self::assertIsString($layer['events']);
        foreach ([
            ['anchor' => ['region' => 'content'] + self::EVENT['anchor']],
            ['popup' => ['kind' => 'metadata', 'key' => 'music-2']],
            // A caret in the toolbar's search box is the reader's own.
            [
                'anchor' => null,
                'caret' => ['selector' => 'input[name="q"]', 'region' => 'toolbar', 'start' => 0, 'end' => 0],
            ],
        ] as $invalid) {
            $this->post($layer['events'], $layer['csrf'], ['grant' => $layer['grant'], ...$invalid] + self::EVENT, 400);
        }
    }

    public function testARevokedFolderIsRefusedAtOnce(): void
    {
        $layer = self::layer($this->open('/admin/library/music'));
        self::assertIsString($layer['events']);
        $this->places()->revoke('music');
        $this->post($layer['session'], $layer['csrf'], ['grant' => $layer['grant']], 403);
        $this->post($layer['events'], $layer['csrf'], ['grant' => $layer['grant'], ...self::EVENT], 403);
        // Another folder is still shared.
        $films = self::layer($this->open('/admin/library/films'));
        $this->post($films['session'], $films['csrf'], ['grant' => $films['grant']]);
    }

    public function testAPageInNoPlaceHasNoLayer(): void
    {
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/library/music');
        // The login page has no place: nothing to render, whoever asks.
        $page = $this->client->request('GET', '/login');
        self::assertCount(0, $page->filter('[data-collaborate-layer]'));
    }

    private function places(): HostPlaces
    {
        $places = static::getContainer()->get(HostPlaces::class);
        self::assertInstanceOf(HostPlaces::class, $places);

        return $places;
    }
}
