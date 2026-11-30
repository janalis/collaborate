<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Functional;

use Janalis\Collaborate\Bridge\Bridge;
use Janalis\Collaborate\CollaborateBundle;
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
use Janalis\Collaborate\Doctrine\RecordIdentifier;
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
use Janalis\Collaborate\Twig\CollaborateExtension;
use Janalis\Collaborate\Updates\UpdatesSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;

/** A page renewing its page grant in the background leaves the flash messages to the page the user sees next. */
#[UsesClass(ChangeCollector::class)]
#[UsesClass(CollaborateFormExtension::class)]
#[UsesClass(FormSchemaDescriber::class)]
#[UsesClass(UpdatesSubscriber::class)]
#[UsesClass(DraftSave::class)]
#[UsesClass(DraftJournal::class)]
#[UsesClass(DraftValues::class)]
#[UsesClass(EventValidator::class)]
#[UsesClass(FieldEvents::class)]
#[UsesClass(SourceHistory::class)]
#[UsesClass(FieldDefinitions::class)]
#[UsesClass(RecordIdentifier::class)]
#[CoversClass(RenewSubscriber::class)]
#[UsesClass(CollaborateBundle::class)]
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
#[UsesClass(PageGrant::class)]
#[UsesClass(DraftAccess::class)]
#[UsesClass(Grant::class)]
#[UsesClass(HubPublisher::class)]
#[UsesClass(Topics::class)]
#[UsesClass(SecurityCollaboratorProvider::class)]
#[UsesClass(CollaborateExtension::class)]
#[UsesClass(Notice::class)]
#[UsesClass(HubSessions::class)]
#[UsesClass(HubSession::class)]
#[UsesClass(MercureTransport::class)]
#[UsesClass(Subscription::class)]
#[UsesClass(PublishFailedException::class)]
#[UsesClass(Bridge::class)]
#[UsesClass(SymfonyCurrentUser::class)]
#[UsesClass(FormDraft::class)]
#[UsesClass(RecordId::class)]
#[UsesClass(DraftLocks::class)]
#[UsesClass(DraftView::class)]
#[UsesClass(JournalStore::class)]
#[UsesClass(FieldNames::class)]
#[UsesClass(Collaborator::class)]
final class RenewTest extends CollaborateWebTestCase
{
    public function testARenewalRenderKeepsTheFlashesAnotherTabQueued(): void
    {
        $client = $this->signIn();
        $this->queueFlash($client, 'Saved in another tab');

        $crawler = $client->request('GET', '/admin/page', server: ['HTTP_X_COLLABORATE_RENEW' => '1']);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Saved in another tab', (string) $client->getResponse()->getContent());
        self::assertNotSame('', (string) $crawler->filter('[data-collaborate-layer]')->attr('data-grant'));
        $client->request('GET', '/admin/page');
        self::assertStringContainsString('Saved in another tab', (string) $client->getResponse()->getContent());
        $client->request('GET', '/admin/page');
        self::assertStringNotContainsString('Saved in another tab', (string) $client->getResponse()->getContent());
    }

    public function testAnOrdinaryRenderReadsTheFlashes(): void
    {
        $client = $this->signIn();
        $this->queueFlash($client, 'Shown once');

        $client->request('GET', '/admin/page');
        self::assertStringContainsString('Shown once', (string) $client->getResponse()->getContent());
        $client->request('GET', '/admin/page', server: ['HTTP_X_COLLABORATE_RENEW' => '1']);
        $client->request('GET', '/admin/page');
        self::assertStringNotContainsString('Shown once', (string) $client->getResponse()->getContent());
    }

    private function queueFlash(KernelBrowser $client, string $message): void
    {
        $factory = $client->getContainer()->get('session.factory');
        self::assertInstanceOf(SessionFactoryInterface::class, $factory);
        $session = $factory->createSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        $cookie = $client->getCookieJar()->get($session->getName());
        self::assertNotNull($cookie);
        $session->setId($cookie->getValue());
        $session->start();
        $session->getFlashBag()->add('success', $message);
        $session->save();
    }
}
