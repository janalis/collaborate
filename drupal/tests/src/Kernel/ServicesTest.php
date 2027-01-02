<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Kernel;

use Drupal\collaborate\Bridge\EntityForms;
use Drupal\collaborate\Hook\CollaborateHooks;
use Drupal\collaborate\Security\DrupalCurrentUser;
use Drupal\collaborate\Storage\Connections;
use Drupal\collaborate\Storage\Schema;
use Drupal\KernelTests\KernelTestBase;
use Janalis\Collaborate\Bridge\Bridge;
use Janalis\Collaborate\Controller\DraftController;
use Janalis\Collaborate\Controller\HubController;
use Janalis\Collaborate\Draft\DraftJournal;
use Janalis\Collaborate\Draft\FormDraft;
use Janalis\Collaborate\Draft\HeadlessDraft;
use Janalis\Collaborate\Hub\Transport\HubTransportInterface;
use Janalis\Collaborate\Hub\Transport\Mercure\MercureTransport;
use Janalis\Collaborate\Security\CurrentUserInterface;
use Janalis\Collaborate\Twig\CollaborateExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Container;

/** The bundle's services in Drupal's container, on the module's adapters and Drupal's database. */
#[RunTestsInSeparateProcesses]
final class ServicesTest extends KernelTestBase
{
    protected static $modules = ['system', 'user', 'collaborate'];

    protected function setUp(): void
    {
        parent::setUp();
        // Read when the hub is made, not when the container is built.
        $this->setSetting('collaborate_mercure', [
            'url' => 'http://127.0.0.1:9/.well-known/mercure',
            'jwt_secret' => str_repeat('k', 32),
        ]);
        Schema::default()->install();
    }

    public function testTheBundlesServicesRunOnTheModulesAdapters(): void
    {
        self::assertSame(Bridge::Drupal->value, $this->container->getParameter('collaborate.bridge'));
        self::assertSame('use collaborate', $this->container->getParameter('collaborate.role'));
        self::assertInstanceOf(DrupalCurrentUser::class, $this->container->get(CurrentUserInterface::class));
        foreach ([
            CollaborateExtension::class,
            DraftController::class,
            HubController::class,
            FormDraft::class,
            // The module's checker admits a record's headless session as it does its form's.
            HeadlessDraft::class,
            EntityForms::class,
        ] as $id) {
            self::assertTrue($this->container->has($id), $id);
            self::assertInstanceOf($id, $this->container->get($id));
        }
        self::assertInstanceOf(MercureTransport::class, $this->container->get(HubTransportInterface::class));
    }

    /** A service the bundle adds, and the wiring pass does not map, fails here rather than on a page. */
    public function testEveryServiceOfTheBundleIsBuilt(): void
    {
        // Drupal declares the test container as Symfony's interface; the one it builds lists its services.
        self::assertInstanceOf(Container::class, $this->container);
        $ids = array_values(array_filter(
            $this->container->getServiceIds(),
            static fn(string $id): bool => (
                str_starts_with($id, 'Janalis\\Collaborate\\') || str_starts_with($id, 'janalis_collaborate.')
            ),
        ));

        self::assertGreaterThan(20, \count($ids));
        foreach ($ids as $id) {
            self::assertIsObject($this->container->get($id), $id);
        }
    }

    public function testTheJournalWritesItsTablesUnderTheTestsPrefix(): void
    {
        $journal = $this->container->get(DraftJournal::class);
        self::assertInstanceOf(DraftJournal::class, $journal);
        $fields = ['title[0][value]' => ['type' => 'text', 'initial' => 'Saved', 'formName' => 'title[0][value]']];

        $joined = $journal->join(hash('sha256', 'node:article:1'), $fields, microtime(true));

        self::assertSame('Saved', $joined['fields']['title[0][value]']['value'] ?? null);
        $prefixed = Connections::prefix() . 'collaborate_draft';
        self::assertSame(
            1,
            (int) $this->container->get('database')->query('SELECT COUNT(*) FROM {collaborate_draft}')->fetchField(),
            $prefixed,
        );
    }

    /** Each page's grant is cached with its fields' values: one nobody asks for again is deleted by cron. */
    public function testCronDeletesTheGrantsThatExpired(): void
    {
        $cache = $this->container->get('collaborate.grant_cache');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->save($cache->getItem('collaborate_grant.kept')->set(['fields' => []])->expiresAfter(3600));
        $cache->save($cache->getItem('collaborate_grant.gone')->set(['fields' => []])->expiresAfter(1));
        $count = static fn(): int => (int) \Drupal::database()
            ->select('collaborate_grant_cache')
            ->countQuery()
            ->execute()
            ?->fetchField();
        self::assertSame(2, $count());
        sleep(2);

        $hooks = $this->container->get(CollaborateHooks::class);
        self::assertInstanceOf(CollaborateHooks::class, $hooks);
        $hooks->cron();

        self::assertSame(1, $count());
        self::assertTrue($cache->getItem('collaborate_grant.kept')->isHit());
    }
}
