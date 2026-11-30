<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Unit;

use EasyCorp\Bundle\EasyAdminBundle\EasyAdminBundle;
use EasyCorp\Bundle\EasyAdminBundle\Form\Type\CrudAutocompleteType;
use Janalis\Collaborate\Access\DraftAccessCheckerInterface;
use Janalis\Collaborate\Bridge\Bridge;
use Janalis\Collaborate\Bridge\EasyAdmin\EasyAdminFormContext;
use Janalis\Collaborate\CollaborateBundle;
use Janalis\Collaborate\Command\HubServeCommand;
use Janalis\Collaborate\Controller\CursorController;
use Janalis\Collaborate\Controller\HubController;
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
use Janalis\Collaborate\Form\CollaborateFormExtension;
use Janalis\Collaborate\Form\FormContextInterface;
use Janalis\Collaborate\Hub\HubGuard;
use Janalis\Collaborate\Hub\RenewSubscriber;
use Janalis\Collaborate\Hub\Transport\HubTransportInterface;
use Janalis\Collaborate\Hub\Transport\Mercure\MercureTransport;
use Janalis\Collaborate\Hub\Transport\PresenceProbeInterface;
use Janalis\Collaborate\Hub\Transport\WebSocket\Keys;
use Janalis\Collaborate\Hub\Transport\WebSocket\WebSocketTransport;
use Janalis\Collaborate\Identity\CollaboratorProviderInterface;
use Janalis\Collaborate\Tests\Fixtures\Arrays;
use Janalis\Collaborate\Twig\CollaborateExtension;
use Janalis\Collaborate\Updates\UpdatesSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\MercureBundle\MercureBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(CollaborateBundle::class)]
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
#[CoversClass(Bridge::class)]
final class CollaborateBundleTest extends TestCase
{
    public function testEveryOptionBecomesAParameter(): void
    {
        $container = $this->load([
            'colors' => ['red', 'green'],
            'hub' => [
                'mercure' => ['name' => 'collaboration'],
                'max_drafts' => 4,
                'websocket' => [
                    'secret' => 'current-websocket-secret',
                    'previous_secret' => 'previous-websocket-secret',
                ],
            ],
            'drafts' => ['compact' => ['idle' => 30]],
        ]);
        self::assertSame(['red', 'green'], $container->getParameter('collaborate.colors'));
        self::assertSame('collaboration', $container->getParameter('collaborate.hub.mercure.name'));
        // The name hosts read before 0.4.
        self::assertSame('collaboration', $container->getParameter('collaborate.hub.name'));
        self::assertSame(4, $container->getParameter('collaborate.hub.max_drafts'));
        self::assertSame(30, $container->getParameter('collaborate.drafts.compact.idle'));
        self::assertSame(1_048_576, $container->getParameter('collaborate.drafts.compact.bytes'));
        // Lists stay whole, branches are parameters too.
        self::assertSame([], $container->getParameter('collaborate.drafts.rich_text.block_prefixes'));
        self::assertFalse($container->hasParameter('collaborate.colors.0'));
        $hub = Arrays::at($container->getParameter('collaborate.hub'));
        self::assertSame(['name' => 'collaboration'], $hub['mercure']);
        // The secrets of the WebSocket hub are no parameters.
        self::assertNull($container->getParameter('collaborate.hub.websocket.secret'));
        self::assertNull($container->getParameter('collaborate.hub.websocket.previous_secret'));
        $parameters = serialize($container->getParameterBag()->all());
        self::assertStringNotContainsString('websocket-secret', $parameters);
        $root = Arrays::at($container->getParameter('collaborate'));
        self::assertSame('ROLE_ADMIN', $root['role']);
        self::assertNull($container->getParameter('collaborate.drafts.rich_text.schema_option'));
    }

    public function testUpdatesFollowSharedDraftsUnlessSet(): void
    {
        self::assertFalse($this->load([])->getParameter('collaborate.updates.enabled'));
        self::assertTrue($this->load(['drafts' => true])->getParameter('collaborate.updates.enabled'));
        self::assertFalse($this->load(['drafts' => true, 'updates' => ['enabled' => false]])->getParameter(
            'collaborate.updates.enabled',
        ));
        self::assertTrue($this->load(['updates' => ['enabled' => true]])->getParameter('collaborate.updates.enabled'));
    }

    public function testUpdatesFollowAnEnvDrivenSharedDraftsFlagAtRuntime(): void
    {
        foreach (['1' => true, '0' => false] as $flag => $expected) {
            $container = $this->merge(['drafts' => ['enabled' => '%env(bool:COLLABORATE_TEST_DRAFTS)%']], [
                'env(COLLABORATE_TEST_DRAFTS)' => (string) $flag,
            ]);
            $updates = $container->getParameter('collaborate.updates.enabled');
            self::assertSame($container->getParameter('collaborate.drafts.enabled'), $updates);
            self::assertSame($expected, $container->resolveEnvPlaceholders($updates, true));
        }
    }

    public function testAnEnvDrivenNotificationsFlagIsRefused(): void
    {
        // Notifications load services, routes and a Doctrine mapping as the container is built: a flag the
        // environment sets later would leave them half on, so it is refused instead of read as off.
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('collaborate.notifications.enabled must be true or false');
        $this->merge(['notifications' => ['enabled' => '%env(bool:COLLABORATE_TEST_NOTIFICATIONS)%']], [
            'env(COLLABORATE_TEST_NOTIFICATIONS)' => '1',
        ]);
    }

    public function testAliasesTheConfiguredServices(): void
    {
        $container = $this->load([
            'identity' => 'app.collaborators',
            'access' => 'app.draft_access',
            'hub' => ['mercure' => ['name' => 'collaboration']],
            'drafts' => ['grant_cache' => 'cache.grants'],
        ]);
        self::assertSame('app.collaborators', (string) $container->getAlias(CollaboratorProviderInterface::class));
        self::assertSame('app.draft_access', (string) $container->getAlias(DraftAccessCheckerInterface::class));
        self::assertSame('cache.grants', (string) $container->getAlias('janalis_collaborate.grant_cache'));
        self::assertSame('mercure.hub.collaboration', (string) $container->getAlias('janalis_collaborate.mercure_hub'));
        self::assertFalse($container->hasAlias('janalis_collaborate.hub'));
        self::assertSame(MercureTransport::class, (string) $container->getAlias(HubTransportInterface::class));
        self::assertSame(MercureTransport::class, (string) $container->getAlias(PresenceProbeInterface::class));
        self::assertEquals(
            new Reference('janalis_collaborate.mercure_hub'),
            $container->getDefinition(MercureTransport::class)->getArgument(0),
        );
        self::assertFalse($container->hasAlias('janalis_collaborate.limiter.cursors'));
        self::assertFalse($container->hasAlias('janalis_collaborate.limiter.drafts'));
    }

    public function testAliasesTheRateLimitersOnlyWhenConfigured(): void
    {
        $container = $this->load([
            'cursors' => ['rate_limiter' => 'limiter.cursor_events'],
            'drafts' => ['rate_limiter' => 'limiter.draft_requests'],
        ]);
        self::assertSame('limiter.cursor_events', (string) $container->getAlias('janalis_collaborate.limiter.cursors'));
        self::assertSame('limiter.draft_requests', (string) $container->getAlias('janalis_collaborate.limiter.drafts'));
        self::assertFalse($this->load(['cursors' => ['rate_limiter' => '']])->hasAlias(
            'janalis_collaborate.limiter.cursors',
        ));
        // A branch without a limiter does not keep the next one from aliasing its own.
        $drafts = $this->load(['drafts' => ['rate_limiter' => 'limiter.draft_requests']]);
        self::assertFalse($drafts->hasAlias('janalis_collaborate.limiter.cursors'));
        self::assertSame('limiter.draft_requests', (string) $drafts->getAlias('janalis_collaborate.limiter.drafts'));

        self::assertEquals(
            new Reference('janalis_collaborate.limiter.cursors', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $container->getDefinition(HubGuard::class)->getArgument(5),
        );
    }

    public function testAliasesThePlaceProviderOnlyWhenConfigured(): void
    {
        $container = $this->load(['cursors' => ['places' => 'app.places']]);
        self::assertSame('app.places', (string) $container->getAlias('janalis_collaborate.places'));
        self::assertFalse($this->load(['cursors' => ['places' => '']])->hasAlias('janalis_collaborate.places'));
        self::assertFalse($this->load([])->hasAlias('janalis_collaborate.places'));
        $places = new Reference('janalis_collaborate.places', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        self::assertEquals($places, $container->getDefinition(HubGuard::class)->getArgument(6));
        self::assertEquals($places, $container->getDefinition(PageGrant::class)->getArgument(4));
        self::assertSame(
            CollaborateBundle::IGNORED_PARAMETERS,
            $container->getParameter('collaborate.cursors.ignored_parameters'),
        );
    }

    public function testASentenceKeepsItsPlaceholders(): void
    {
        // `%%name%%`, as YAML or a kernel writes it: the configuration reaches the extension escaped still.
        $container = $this->load(['cursors' => ['popups' => ['share' => ['where' => 'in the sharing of %%name%%']]]]);
        // As a compiled container holds them: resolved, then unescaped.
        $bag = $container->getParameterBag();
        self::assertSame(
            ['share' => ['where' => 'in the sharing of %name%', 'line' => 'Also open by %names%.']],
            $bag->unescapeValue($bag->resolveValue('%collaborate.cursors.popups%')),
        );
        self::assertSame(
            'in the sharing of %name%',
            $bag->unescapeValue($bag->resolveValue('%collaborate.cursors.popups.share.where%')),
        );
    }

    public function testRegistersTheHubServicesAndTheCursorControllerEvenWithCursorsDisabled(): void
    {
        $container = $this->load(['cursors' => false]);
        self::assertFalse($container->getParameter('collaborate.cursors.enabled'));
        foreach ([HubController::class, CursorController::class] as $controller) {
            self::assertTrue($container->getDefinition($controller)->hasTag('controller.service_arguments'));
        }
        self::assertTrue($container->getDefinition(RenewSubscriber::class)->hasTag('kernel.event_subscriber'));
        self::assertTrue($container->getDefinition(CollaborateExtension::class)->hasTag('twig.extension'));
        self::assertSame(
            '%collaborate.cursors.enabled%',
            $container->getDefinition(CursorController::class)->getArgument(3),
        );
    }

    public function testTheAutoBridgeIsEasyAdminWhenItsBundleIsRegistered(): void
    {
        $registered = $this->load([], [
            'EasyAdminBundle' => EasyAdminBundle::class,
            'MercureBundle' => MercureBundle::class,
        ]);
        foreach ([
            'core.php',
            'hub.php',
            'hub_mercure.php',
            'cursors.php',
            'drafts.php',
            'bridge_easyadmin.php',
            'gedmo.php',
        ] as $file) {
            self::assertContains($file, $this->files($registered));
        }
        self::assertSame('easyadmin', $registered->getParameter('collaborate.bridge'));
        self::assertSame(Bridge::EasyAdmin->regions(), $registered->getParameter('collaborate.cursors.regions'));
        self::assertTrue($registered->hasDefinition(EasyAdminFormContext::class));
        self::assertSame(
            [CrudAutocompleteType::class],
            $registered->getDefinition(CollaborateFormExtension::class)->getArgument('$ownerMappers'),
        );
        self::assertSame(
            '%collaborate.bridge%',
            $registered->getDefinition(CollaborateExtension::class)->getArgument(10),
        );
    }

    public function testTheNoneBridgeLoadsNoAdapter(): void
    {
        // Installed (a dev dependency here) but not registered, or registered and turned away: no adapter.
        foreach ([
            $this->load([], ['FrameworkBundle' => FrameworkBundle::class, 'MercureBundle' => MercureBundle::class]),
            $this->load([]),
            $this->load(['bridge' => 'none'], [
                'EasyAdminBundle' => EasyAdminBundle::class,
                'MercureBundle' => MercureBundle::class,
            ]),
        ] as $plain) {
            self::assertSame('none', $plain->getParameter('collaborate.bridge'));
            self::assertSame(Bridge::None->regions(), $plain->getParameter('collaborate.cursors.regions'));
            self::assertNotContains('bridge_easyadmin.php', $this->files($plain));
            self::assertFalse($plain->hasDefinition(EasyAdminFormContext::class));
            self::assertFalse($plain->hasAlias(FormContextInterface::class));
            self::assertContains('drafts.php', $this->files($plain));
            // A host's own save announces its draft's checkpoint: the change collection does not need EasyAdmin.
            self::assertTrue($plain->getDefinition(ChangeCollector::class)->hasTag('doctrine.event_listener'));
            self::assertTrue($plain->getDefinition(UpdatesSubscriber::class)->hasTag('kernel.event_subscriber'));
        }
    }

    public function testTheEasyAdminBridgeNeedsItsBundleRegistered(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(
            'The easyadmin bridge of collaborate.bridge needs easycorp/easyadmin-bundle: require and register it, or set collaborate.bridge to none.',
        );
        $this->load(['bridge' => 'easyadmin'], ['MercureBundle' => MercureBundle::class]);
    }

    public function testTheEasyAdminBridgeIsTakenAtItsWordWhenTheBundlesAreUnknown(): void
    {
        $container = $this->load(['bridge' => 'easyadmin']);
        self::assertContains('bridge_easyadmin.php', $this->files($container));
    }

    public function testConfiguredRegionsReplaceTheBridges(): void
    {
        $container = $this->load(['cursors' => ['regions' => ['list' => '#list', 'body' => 'body']]], [
            'EasyAdminBundle' => EasyAdminBundle::class,
            'MercureBundle' => MercureBundle::class,
        ]);
        self::assertSame(
            ['list' => '#list', 'body' => 'body'],
            $container->getParameter('collaborate.cursors.regions'),
        );
    }

    public function testTheMercureTransportNeedsMercureBundleRegistered(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(
            'The mercure transport of collaborate.hub needs symfony/mercure-bundle: require and register it, or set collaborate.hub.transport to websocket.',
        );
        $this->load([], ['FrameworkBundle' => FrameworkBundle::class]);
    }

    public function testTheWebSocketTransportNeedsNoMercureAndKeepsItsSecretsOutOfTheParameters(): void
    {
        $secret = 'a-secret-of-thirty-two-bytes-ok!';
        $previous = 'the-previous-secret-of-32-bytes!';
        // No MercureBundle registered: the websocket transport does not need it.
        $container = $this->load([
            'hub' => [
                'transport' => 'websocket',
                'websocket' => [
                    'public_url' => '/collaborate-hub',
                    'secret' => $secret,
                    'previous_secret' => $previous,
                ],
            ],
        ], ['FrameworkBundle' => FrameworkBundle::class]);

        self::assertContains('hub_websocket.php', $this->files($container));
        self::assertNotContains('hub_mercure.php', $this->files($container));
        self::assertFalse($container->hasAlias('janalis_collaborate.mercure_hub'));
        self::assertSame(WebSocketTransport::class, (string) $container->getAlias(HubTransportInterface::class));
        self::assertSame(WebSocketTransport::class, (string) $container->getAlias(PresenceProbeInterface::class));
        self::assertSame([$secret, $previous], $container->getDefinition(Keys::class)->getArguments());
        self::assertTrue($container->getDefinition(HubServeCommand::class)->hasTag('console.command'));
        self::assertSame(
            '%collaborate.hub.websocket%',
            $container->getDefinition(HubServeCommand::class)->getArgument(7),
        );
        // The page learns which way to send its cursor events from the transport: `cursor_events` reaches both.
        self::assertSame(
            '%collaborate.hub.websocket.cursor_events%',
            $container->getDefinition(WebSocketTransport::class)->getArgument(8),
        );
        $parameters = (string) json_encode($container->getParameterBag()->all());
        self::assertStringNotContainsString($secret, $parameters);
        self::assertStringNotContainsString($previous, $parameters);
        self::assertNull($container->getParameter('collaborate.hub.websocket.secret'));
    }

    #[IgnoreDeprecations]
    public function testTheHubNameOfBeforeStillNamesTheMercureHub(): void
    {
        $this->expectUserDeprecationMessage(
            'Since janalis/collaborate 0.4: The "collaborate.hub.name" option is deprecated, use "collaborate.hub.mercure.name" instead.',
        );
        $container = $this->load(['hub' => ['name' => 'collaboration']]);
        self::assertSame('collaboration', $container->getParameter('collaborate.hub.name'));
        self::assertSame('mercure.hub.collaboration', (string) $container->getAlias('janalis_collaborate.mercure_hub'));
    }

    /**
     * Loads the configuration as a kernel does: an env placeholder reaches the extension as a placeholder string.
     *
     * @param array<string, mixed>  $config
     * @param array<string, string> $parameters
     */
    private function merge(array $config, array $parameters): ContainerBuilder
    {
        $container = self::container();
        // The bundle prepends the configuration of these extensions.
        foreach (['framework', 'twig', 'doctrine'] as $prepended) {
            $container->registerExtension(new class($prepended) extends Extension {
                public function __construct(
                    private readonly string $name,
                ) {}

                public function getAlias(): string
                {
                    return $this->name;
                }

                public function load(array $configs, ContainerBuilder $container): void {}
            });
        }
        $container->registerExtension($this->extension());
        $container->loadFromExtension('collaborate', $config);
        foreach ($parameters as $name => $value) {
            $container->setParameter($name, $value);
        }
        new MergeExtensionConfigurationPass()->process($container);

        return $container;
    }

    /** A container as a kernel starts it; Symfony 7.4.0 reads the environment while loading a bundle extension. */
    private static function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());

        return $container;
    }

    /** @return list<string> the basenames of the files the container loaded */
    private function files(ContainerBuilder $container): array
    {
        return array_map(static fn(FileResource $resource): string => basename(
            $resource->getResource(),
        ), array_values(array_filter($container->getResources(), static fn(object $resource): bool => $resource instanceof FileResource)));
    }

    /**
     * @param array<string, mixed>        $config
     * @param array<string, class-string>|null $bundles `kernel.bundles`, unset when null
     */
    private function load(array $config, ?array $bundles = null): ContainerBuilder
    {
        $container = self::container();
        if (null !== $bundles) {
            $container->setParameter('kernel.bundles', $bundles);
        }
        $this->extension()->load([$config], $container);

        return $container;
    }

    private function extension(): ExtensionInterface
    {
        $extension = new CollaborateBundle()->getContainerExtension();
        self::assertNotNull($extension);

        return $extension;
    }
}
