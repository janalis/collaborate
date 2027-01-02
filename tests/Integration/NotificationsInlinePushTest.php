<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Integration;

use Janalis\Collaborate\Bridge\Bridge;
use Janalis\Collaborate\CollaborateBundle;
use Janalis\Collaborate\Controller\PushController;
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
use Janalis\Collaborate\Draft\DraftView;
use Janalis\Collaborate\Draft\EventValidator;
use Janalis\Collaborate\Draft\FieldEvents;
use Janalis\Collaborate\Draft\FieldNames;
use Janalis\Collaborate\Draft\FormDraft;
use Janalis\Collaborate\Draft\JournalStore;
use Janalis\Collaborate\Draft\RecordId;
use Janalis\Collaborate\Draft\SourceHistory;
use Janalis\Collaborate\Form\CollaborateFormExtension;
use Janalis\Collaborate\Form\FormSchemaDescriber;
use Janalis\Collaborate\Grant;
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
use Janalis\Collaborate\Notification\Entity\Notification;
use Janalis\Collaborate\Notification\Entity\PushSubscription;
use Janalis\Collaborate\Notification\Messenger\SendNotification;
use Janalis\Collaborate\Notification\Messenger\SendNotificationHandler;
use Janalis\Collaborate\Notification\Messenger\SendWebPush;
use Janalis\Collaborate\Notification\Messenger\SendWebPushHandler;
use Janalis\Collaborate\Notification\NotificationAccess;
use Janalis\Collaborate\Notification\NotificationCatalog;
use Janalis\Collaborate\Notification\NotificationRepository;
use Janalis\Collaborate\Notification\Notifier;
use Janalis\Collaborate\Notification\Preferences;
use Janalis\Collaborate\Notification\Push\OnlineRecipients;
use Janalis\Collaborate\Notification\Push\PushDispatcher;
use Janalis\Collaborate\Notification\Push\PushPayload;
use Janalis\Collaborate\Notification\Push\PushResult;
use Janalis\Collaborate\Notification\Push\PushSubscriptions;
use Janalis\Collaborate\Security\Collaborator;
use Janalis\Collaborate\Security\SymfonyCurrentUser;
use Janalis\Collaborate\Tests\Application\Host\HostInlinePushKernel;
use Janalis\Collaborate\Twig\CollaborateExtension;
use Janalis\Collaborate\Twig\NotificationRuntime;
use Janalis\Collaborate\Updates\UpdatesSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

/** A bus that sends the pushes to no transport: one that fails may neither fail who notifies nor be sent twice. */
#[CoversClass(CollaborateBundle::class)]
#[CoversClass(Bridge::class)]
#[CoversClass(Notifier::class)]
#[CoversClass(SendNotification::class)]
#[CoversClass(SendNotificationHandler::class)]
#[CoversClass(SendWebPush::class)]
#[CoversClass(SendWebPushHandler::class)]
#[CoversClass(PushDispatcher::class)]
#[CoversClass(HubPublisher::class)]
#[UsesClass(PushController::class)]
#[UsesClass(PageGrant::class)]
#[UsesClass(Configuration::class)]
#[UsesClass(CursorsSection::class)]
#[UsesClass(DraftsSection::class)]
#[UsesClass(HubSection::class)]
#[UsesClass(NamedMap::class)]
#[UsesClass(NotificationsSection::class)]
#[UsesClass(TopicsSection::class)]
#[UsesClass(TypesSection::class)]
#[UsesClass(UpdatesSection::class)]
#[UsesClass(WebPushSection::class)]
#[UsesClass(ChangeCollector::class)]
#[UsesClass(RecordIdentifier::class)]
#[UsesClass(DraftAccess::class)]
#[UsesClass(DraftJournal::class)]
#[UsesClass(DraftSave::class)]
#[UsesClass(EventValidator::class)]
#[UsesClass(FieldEvents::class)]
#[UsesClass(SourceHistory::class)]
#[UsesClass(UpdatesSubscriber::class)]
#[UsesClass(CollaborateFormExtension::class)]
#[UsesClass(FormSchemaDescriber::class)]
#[UsesClass(Grant::class)]
#[UsesClass(RenewSubscriber::class)]
#[UsesClass(Topics::class)]
#[UsesClass(SecurityCollaboratorProvider::class)]
#[UsesClass(Notification::class)]
#[UsesClass(PushSubscription::class)]
#[UsesClass(NotificationAccess::class)]
#[UsesClass(NotificationCatalog::class)]
#[CoversClass(NotificationRepository::class)]
#[UsesClass(Preferences::class)]
#[UsesClass(OnlineRecipients::class)]
#[UsesClass(PushPayload::class)]
#[CoversClass(PushSubscriptions::class)]
#[UsesClass(CollaborateExtension::class)]
#[UsesClass(NotificationRuntime::class)]
#[UsesClass(\Janalis\Collaborate\Notification\Push\PushEndpoints::class)]
#[UsesClass(Notice::class)]
#[UsesClass(HubSessions::class)]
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
final class NotificationsInlinePushTest extends NotificationsTestCase
{
    protected static function kernel(): string
    {
        return HostInlinePushKernel::class;
    }

    /** @return iterable<string, array{PushResult}> */
    public static function failures(): iterable
    {
        yield 'a push service down' => [PushResult::Failed];
        yield 'a push refused' => [PushResult::Refused];
    }

    #[DataProvider('failures')]
    public function testAPushThatFailsDoesNotFailWhoNotifies(PushResult $result): void
    {
        $this->browsers();
        $this->pushes()->answers = [self::ENDPOINT => $result];
        foreach ([self::ALICE, self::BOB] as $recipient) {
            $this->notifier()->write(
                $recipient,
                'record_shared',
                ['%name%' => 'Bob', '%record%' => 'X'],
                null,
                new \DateTimeImmutable(),
            );
        }

        self::assertCount(1, $this->rows(self::ALICE));
        self::assertCount(1, $this->rows(self::BOB));
        self::assertCount(2, $this->pushes()->sent);
    }

    #[DataProvider('failures')]
    public function testAPushThatFailsIsNotSentAgainToTheOtherBrowsers(PushResult $result): void
    {
        $this->browsers();
        $this->pushes()->answers = [self::ENDPOINT => $result];
        $this->share(self::ALICE);
        $this->consume();

        self::assertCount(1, $this->rows());
        self::assertCount(2, $this->pushes()->sent);
        // The notification is written: its message is not retried for a push.
        self::assertCount(1, $this->transport()->getSent());
    }

    /** Two browsers of Alice. */
    private function browsers(): void
    {
        foreach ([self::ENDPOINT, self::ENDPOINT . '2'] as $endpoint) {
            $this->em()->persist(
                new PushSubscription(
                    self::ALICE,
                    $endpoint,
                    self::KEYS['p256dh'],
                    self::KEYS['auth'],
                    'aes128gcm',
                    new \DateTimeImmutable(),
                ),
            );
        }
        $this->em()->flush();
    }

    private function transport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.' . HostInlinePushKernel::TRANSPORT);
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /**
     * Runs a worker until the transport holds no message it did not handle. Not messenger:consume: the console
     * boots the kernel again, which resets the in-memory transport.
     */
    private function consume(): void
    {
        $bus = static::getContainer()->get('messenger.default_bus');
        $dispatcher = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $limit = iterator_count(
            (static fn(iterable $envelopes): \Generator => yield from $envelopes)($this->transport()->get()),
        );
        $listener = new StopWorkerOnMessageLimitListener($limit);
        $dispatcher->addSubscriber($listener);
        try {
            new Worker([HostInlinePushKernel::TRANSPORT => $this->transport()], $bus, $dispatcher)->run(['sleep' => 0]);
        } finally {
            $dispatcher->removeSubscriber($listener);
        }
    }
}
