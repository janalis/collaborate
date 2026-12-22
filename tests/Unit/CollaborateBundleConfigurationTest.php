<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Unit;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\DoctrineExtension;
use Janalis\Collaborate\Bridge\Bridge;
use Janalis\Collaborate\CollaborateBundle;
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
use Janalis\Collaborate\Tests\Fixtures\Arrays;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\FrameworkExtension;
use Symfony\Bundle\TwigBundle\DependencyInjection\TwigExtension;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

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
final class CollaborateBundleConfigurationTest extends TestCase
{
    public function testTheDefaults(): void
    {
        $config = $this->process([]);
        self::assertSame('auto', $config['bridge']);
        self::assertSame('janalis_collaborate.identity.security', $config['identity']);
        self::assertSame('janalis_collaborate.access.role', $config['access']);
        self::assertSame('ROLE_ADMIN', $config['role']);
        self::assertSame('System', $config['system_label']);
        self::assertSame(CollaborateBundle::COLORS, $config['colors']);
        self::assertSame(
            [
                'transport' => 'mercure',
                'mercure' => ['name' => 'default'],
                'websocket' => [
                    'public_url' => null,
                    'path' => null,
                    'publish_url' => 'http://127.0.0.1:8091',
                    'publish_socket' => null,
                    'listen' => '127.0.0.1:8090',
                    'publish_listen' => '127.0.0.1:8091',
                    'socket_mode' => 0o660,
                    'secret' => null,
                    'previous_secret' => null,
                    'allowed_origins' => [],
                    'trusted_proxies' => [],
                    'cursor_events' => true,
                    'ping_interval' => 25,
                    'max_connections' => 1000,
                    'max_connections_per_ip' => 0,
                    'max_connections_per_user' => 50,
                    'max_pending' => 1000,
                    'max_message_size' => 16_384,
                    'max_buffer' => 1_048_576,
                    'shutdown_timeout' => 10,
                ],
                'topic_prefix' => 'urn:collaborate:',
                'subscription_ttl' => 300,
                'renew_interval' => 240,
                'publish_pause' => 5,
                'max_drafts' => 8,
            ],
            $config['hub'],
        );
        self::assertSame(
            [
                'enabled' => true,
                'rate_limiter' => null,
                'grant_ttl' => 36_000,
                'throttle' => 100,
                'heartbeat' => 5,
                'expiry' => 15,
                'max_avatars' => 5,
                'max_event_bytes' => 4096,
                'places' => null,
                'ignored_parameters' => CollaborateBundle::IGNORED_PARAMETERS,
                // The bridge's, set when the extension loads.
                'regions' => [],
                'key_attribute' => null,
                'key_scope' => 'body',
                'anchor_attributes' => CollaborateBundle::ANCHOR_ATTRIBUTES,
                'anchor_classes' => false,
                'caret_regions' => [],
                'popups' => [],
                'idle' => 0,
                'markers' => false,
                'edges' => null,
                'top_layer' => false,
                'presence' => 'avatars',
                'distinct_colors' => false,
                'silent_alone' => false,
                'share_stream' => false,
            ],
            $config['cursors'],
        );
        $drafts = Arrays::at($config, 'drafts');
        self::assertFalse($drafts['enabled']);
        self::assertNull($drafts['rate_limiter']);
        self::assertSame('cache.app', $drafts['grant_cache']);
        self::assertSame(2_097_152, $drafts['max_request_bytes']);
        self::assertSame(['bytes' => 1_048_576, 'fields' => 5_000, 'idle' => 60], $drafts['compact']);
        self::assertSame(
            ['block_prefixes' => [], 'schema_option' => null, 'ckeditor_version' => null],
            $drafts['rich_text'],
        );
        self::assertSame(CollaborateBundle::SENSITIVE_FIELDS, $drafts['sensitive_fields']);
        $updates = Arrays::at($config, 'updates');
        self::assertNull($updates['enabled']);
        self::assertSame('#^/admin(?:/|$)#', $updates['path_pattern']);
        self::assertSame(['updatedAt'], $updates['ignored_fields']);
    }

    #[IgnoreDeprecations]
    public function testTheHubNameOfBeforeIsTheMercureHubName(): void
    {
        $this->expectUserDeprecationMessage(
            'Since janalis/collaborate 0.4: The "collaborate.hub.name" option is deprecated, use "collaborate.hub.mercure.name" instead.',
        );
        $hub = Arrays::at($this->process(['hub' => ['name' => 'collaboration', 'max_drafts' => 4]]), 'hub');
        self::assertSame(['name' => 'collaboration'], $hub['mercure']);
        self::assertArrayNotHasKey('name', $hub);
        // The rest of the branch is kept.
        self::assertSame(4, $hub['max_drafts']);
    }

    public function testTheMercureHubIsNamedOnce(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Set "collaborate.hub.mercure.name" alone, not "collaborate.hub.name" too.');
        $this->process(['hub' => ['name' => 'old', 'mercure' => ['name' => 'new']]]);
    }

    public function testTheMercureHubNameIsNotEmpty(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process(['hub' => ['mercure' => ['name' => '']]]);
    }

    public function testASubscriptionIsRenewedBeforeItExpires(): void
    {
        $hub = Arrays::at($this->process(['hub' => ['subscription_ttl' => 60, 'renew_interval' => 59]]), 'hub');
        self::assertSame(59, $hub['renew_interval']);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(
            'collaborate.hub.renew_interval must be shorter than collaborate.hub.subscription_ttl.',
        );
        $this->process(['hub' => ['subscription_ttl' => 60, 'renew_interval' => 60]]);
    }

    public function testTheWebSocketTransportIsConfigured(): void
    {
        $websocket = Arrays::at(
            $this->process([
                'hub' => [
                    'transport' => 'websocket',
                    'websocket' => ['public_url' => '/hub', 'secret' => str_repeat('s', 32)],
                ],
            ]),
            'hub',
            'websocket',
        );
        self::assertSame('/hub', $websocket['public_url']);
        // The mercure transport reads neither.
        self::assertSame('mercure', Arrays::at($this->process(['hub' => ['websocket' => []]]), 'hub')['transport']);
        self::assertSame(
            'mercure',
            Arrays::at($this->process(['hub' => ['transport' => 'mercure']]), 'hub')['transport'],
        );
    }

    public function testTheSocketsModeIsAFileMode(): void
    {
        self::assertSame(0o777, self::at(
            $this->process(self::option('hub.websocket.socket_mode', 0o777)),
            'hub.websocket.socket_mode',
        ));

        $this->expectException(InvalidConfigurationException::class);
        $this->process(self::option('hub.websocket.socket_mode', 0o1000));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function incompleteWebSockets(): iterable
    {
        yield 'no public url' => [
            ['secret' => str_repeat('s', 32)],
            'The websocket transport needs collaborate.hub.websocket.public_url.',
        ];
        yield 'no secret' => [
            ['public_url' => '/hub'],
            'The websocket transport needs collaborate.hub.websocket.secret, a dedicated secret of 32 bytes or more.',
        ];
    }

    /** @param array<string, mixed> $websocket */
    #[DataProvider('incompleteWebSockets')]
    public function testTheWebSocketTransportNeedsAPublicUrlAndASecret(array $websocket, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->process(['hub' => ['transport' => 'websocket', 'websocket' => $websocket]]);
    }

    public function testAHostDescribesItsPages(): void
    {
        $cursors = Arrays::at($this->process([
            'cursors' => [
                'places' => 'app.places',
                'regions' => ['modal' => 'dialog[open]', 'list-view' => '#list', 'body' => 'body'],
                'key_attribute' => 'data-key',
                'key_scope' => '#list',
                'anchor_attributes' => ['data-action', 'name'],
                'anchor_classes' => true,
                'caret_regions' => ['modal'],
                'popups' => ['metadata' => ['where' => 'in the properties of %%name%%'], 'share' => []],
                'idle' => 60,
                'markers' => true,
                'edges' => '.pane',
                'top_layer' => true,
                'presence' => 'menu',
                'distinct_colors' => true,
                'share_stream' => true,
            ],
        ]), 'cursors');
        self::assertSame('app.places', $cursors['places']);
        // The order of the regions is the one their roots are tried in.
        self::assertSame(['modal' => 'dialog[open]', 'list-view' => '#list', 'body' => 'body'], $cursors['regions']);
        self::assertSame('data-key', $cursors['key_attribute']);
        self::assertSame(['data-action', 'name'], $cursors['anchor_attributes']);
        self::assertSame(
            [
                // Escaped, as YAML writes them: the parameters resolve them.
                'metadata' => ['where' => 'in the properties of %%name%%', 'line' => 'Also open by %%names%%.'],
                'share' => ['where' => 'in %%name%%', 'line' => 'Also open by %%names%%.'],
            ],
            $cursors['popups'],
        );
        self::assertSame('menu', $cursors['presence']);
    }

    public function testAPopupKindKeepsItsDashesAndAvatarsMayBeChosen(): void
    {
        $cursors = Arrays::at($this->process([
            'cursors' => [
                'popups' => ['share-link' => []],
                'presence' => 'avatars',
            ],
        ]), 'cursors');
        self::assertSame(['share-link'], array_keys(Arrays::at($cursors, 'popups')));
        self::assertSame('avatars', $cursors['presence']);
    }

    public function testRegionsReplaceTheDefaultsAcrossFiles(): void
    {
        $extension = $this->extension();
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $extension);
        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        self::assertNotNull($configuration);
        $config = new Processor()->processConfiguration($configuration, [
            ['cursors' => ['regions' => ['first' => '#a'], 'popups' => ['one' => []]]],
            ['cursors' => ['regions' => ['second' => '#b'], 'popups' => ['two' => []]]],
        ]);
        self::assertSame(['second' => '#b'], Arrays::at($config, 'cursors', 'regions'));
        self::assertSame(['two'], array_keys(Arrays::at($config, 'cursors', 'popups')));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidHosts(): iterable
    {
        yield 'a region name with a capital' => [['regions' => ['Modal' => 'dialog']]];
        yield 'a region name ending with a dash' => [['regions' => ['modal-' => 'dialog']]];
        yield 'an empty region selector' => [['regions' => ['modal' => '']]];
        yield 'a key attribute with a space' => [['key_attribute' => 'data key']];
        yield 'a key attribute that is no string' => [['key_attribute' => ['data-key']]];
        yield 'an anchor attribute with a quote' => [['anchor_attributes' => ['data-"x']]];
        yield 'an anchor attribute that is no string' => [['anchor_attributes' => [true]]];
        yield 'a popup kind with an underscore' => [['popups' => ['meta_data' => []]]];
        yield 'an empty key scope' => [['key_scope' => '']];
        yield 'an unknown presence' => [['presence' => 'list']];
    }

    /** @param array<string, mixed> $cursors */
    #[DataProvider('invalidHosts')]
    public function testRefusesAnInvalidHost(array $cursors): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process(['cursors' => $cursors]);
    }

    public function testAKeyAttributeMayBeUnset(): void
    {
        self::assertNull(
            Arrays::at($this->process(['cursors' => ['key_attribute' => null]]), 'cursors')['key_attribute'],
        );
    }

    public function testPrependsTheAssetTemplateAndMappingPaths(): void
    {
        $container = new ContainerBuilder();
        // Symfony 7.4.0 reads the environment and build directory while prepending a bundle extension's configuration.
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        foreach ([new FrameworkExtension(), new TwigExtension(), new DoctrineExtension()] as $extension) {
            $container->registerExtension($extension);
        }
        $extension = $this->extension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $extension->prepend($container);
        $root = \dirname(__DIR__, 2);

        $assets = Arrays::at($container->getExtensionConfig('framework'), 0, 'asset_mapper', 'paths');
        self::assertSame(['@janalis/collaborate'], array_values($assets));
        self::assertSame(realpath($root . '/assets'), realpath((string) array_key_first($assets)));
        $templates = Arrays::at($container->getExtensionConfig('twig'), 0, 'paths');
        self::assertSame(['JanalisCollaborate'], array_values($templates));
        self::assertSame(realpath($root . '/templates'), realpath((string) array_key_first($templates)));
        $mapping = Arrays::at($container->getExtensionConfig('doctrine'), 0, 'orm', 'mappings', 'JanalisCollaborate');
        self::assertSame('attribute', $mapping['type'] ?? null);
        self::assertFalse($mapping['is_bundle'] ?? null);
        self::assertSame('Janalis\Collaborate\Entity', $mapping['prefix'] ?? null);
        self::assertArrayNotHasKey('alias', $mapping);
        self::assertIsString($mapping['dir'] ?? null);
        self::assertSame(realpath($root . '/src/Entity'), realpath($mapping['dir']));
    }

    public function testRefusesAnUnprocessedBridge(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "bridge" option must be a string.');
        $this->loadUnprocessed(['bridge' => null]);
    }

    public function testRefusesUnprocessedCursors(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "cursors" option must be an array.');
        $this->loadUnprocessed(['cursors' => false]);
    }

    /** @return iterable<string, array{string}> */
    public static function bridges(): iterable
    {
        foreach (['auto', 'none', 'easyadmin'] as $bridge) {
            yield $bridge => [$bridge];
        }
    }

    #[DataProvider('bridges')]
    public function testABridgeIsNamed(string $bridge): void
    {
        self::assertSame($bridge, $this->process(['bridge' => $bridge])['bridge']);
    }

    public function testTheDrupalBridgeIsTheModules(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(
            'The drupal bridge is the janalis/collaborate_drupal module\'s: install it in Drupal, the bundle is not loaded there.',
        );
        $this->process(['bridge' => 'drupal']);
    }

    public function testAnUnknownBridgeIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process(['bridge' => 'sonata']);
    }

    public function testRefusesAnUnprocessedBranch(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "drafts" option must be an array.');
        $this->loadUnprocessed(['drafts' => true, 'updates' => []]);
    }

    public function testRefusesAnUnprocessedServiceId(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "identity" option must be a string.');
        $this->loadUnprocessed([
            'drafts' => ['enabled' => false],
            'updates' => ['enabled' => false],
            'notifications' => ['enabled' => false],
            'hub' => ['mercure' => ['name' => 'default'], 'websocket' => []],
        ]);
    }

    public function testRefusesUnprocessedNotifications(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "notifications" option must be an array.');
        $this->loadUnprocessed(['drafts' => ['enabled' => false], 'updates' => ['enabled' => false]]);
    }

    /** @param array<array-key, mixed> $config */
    private function loadUnprocessed(array $config): void
    {
        $container = new ContainerBuilder();
        $file = \dirname(__DIR__, 2) . '/src/CollaborateBundle.php';
        $loader = new PhpFileLoader($container, new FileLocator(\dirname($file)));
        $instanceof = [];
        new CollaborateBundle()->loadExtension(
            $config + ['bridge' => 'none', 'cursors' => []],
            new ContainerConfigurator($container, $loader, $instanceof, $file, $file),
            $container,
        );
    }

    /** @return iterable<string, array{string, int, int}> each integer option: its path, default and minimum */
    public static function integers(): iterable
    {
        $options = [
            'hub.subscription_ttl' => [300, 30],
            'hub.renew_interval' => [240, 10],
            'hub.publish_pause' => [5, 0],
            'hub.max_drafts' => [8, 1],
            'hub.websocket.socket_mode' => [0o660, 0o600],
            'hub.websocket.ping_interval' => [25, 5],
            'hub.websocket.max_connections' => [1000, 1],
            'hub.websocket.max_connections_per_ip' => [0, 0],
            'hub.websocket.max_connections_per_user' => [50, 1],
            'hub.websocket.max_pending' => [1000, 1],
            'hub.websocket.max_message_size' => [16_384, 1024],
            'hub.websocket.max_buffer' => [1_048_576, 65_536],
            'hub.websocket.shutdown_timeout' => [10, 0],
            'cursors.grant_ttl' => [36_000, 60],
            'cursors.throttle' => [100, 16],
            'cursors.heartbeat' => [5, 1],
            'cursors.expiry' => [15, 2],
            'cursors.max_avatars' => [5, 1],
            'cursors.max_event_bytes' => [4096, 512],
            'cursors.idle' => [0, 0],
            'drafts.grant_ttl' => [36_000, 60],
            'drafts.signature_ttl' => [900, 10],
            'drafts.max_request_bytes' => [2_097_152, 65_536],
            'drafts.max_update_bytes' => [262_144, 4096],
            'drafts.max_source_update_bytes' => [16_777_216, 4096],
            'drafts.max_source_draft_bytes' => [33_554_432, 65_536],
            'drafts.max_draft_bytes' => [10_485_760, 65_536],
            'drafts.max_fields' => [10_000, 10],
            'drafts.max_value_depth' => [8, 1],
            'drafts.label_length' => [255, 16],
            'drafts.compact.bytes' => [1_048_576, 1024],
            'drafts.compact.fields' => [5_000, 1],
            'drafts.compact.idle' => [60, 0],
            'drafts.locks.save' => [10, 1],
            'drafts.locks.writer' => [1, 0],
            'drafts.purge.clean_days' => [7, 1],
            'drafts.purge.unsaved_days' => [90, 1],
            'drafts.replay.connected' => [30, 1],
            'drafts.replay.disconnected' => [5, 1],
            'drafts.replay.join_retry' => [12, 0],
            'drafts.replay.next_editor_grace' => [10, 1],
            'updates.association_depth' => [2, 0],
            'updates.chunk' => [100, 1],
        ];
        foreach ($options as $path => [$default, $minimum]) {
            yield $path => [$path, $default, $minimum];
        }
    }

    #[DataProvider('integers')]
    public function testEachIntegerOptionHasItsDefaultAndItsMinimum(string $path, int $default, int $minimum): void
    {
        self::assertSame($default, self::at($this->process([]), $path));
        // A subscription is renewed before it expires: the shortest one is renewed at the shortest interval.
        $renewed = 'hub.subscription_ttl' === $path ? self::option('hub.renew_interval', 10) : [];
        self::assertSame($minimum, self::at(
            $this->process(array_replace_recursive($renewed, self::option($path, $minimum))),
            $path,
        ));

        $this->expectException(InvalidConfigurationException::class);
        $this->process(array_replace_recursive($renewed, self::option($path, $minimum - 1)));
    }

    /** @return iterable<string, array{string, int}> */
    public static function sourceMaximums(): iterable
    {
        yield 'source request' => ['drafts.max_source_update_bytes', 16_777_216];
        yield 'source journal' => ['drafts.max_source_draft_bytes', 33_554_432];
    }

    #[DataProvider('sourceMaximums')]
    public function testSourceLimitsAcceptTheirMaximumAndRejectOneByteMore(string $path, int $maximum): void
    {
        self::assertSame($maximum, self::at($this->process(self::option($path, $maximum)), $path));
        $this->expectException(InvalidConfigurationException::class);
        $this->process(self::option($path, $maximum + 1));
    }

    /** @return array<string, mixed> the configuration setting `$path` to `$value` */
    private static function option(string $path, int $value): array
    {
        $config = $value;
        foreach (array_reverse(explode('.', $path)) as $key) {
            $config = [$key => $config];
        }

        /** @var array<string, mixed> $config */
        return $config;
    }

    /** @param array<array-key, mixed> $config */
    private static function at(array $config, string $path): mixed
    {
        return array_reduce(
            explode('.', $path),
            static function (mixed $config, string $key): mixed {
                self::assertIsArray($config);
                self::assertArrayHasKey($key, $config);

                return $config[$key];
            },
            $config,
        );
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<array-key, mixed>
     */
    private function process(array $config): array
    {
        $extension = $this->extension();
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $extension);
        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        self::assertNotNull($configuration);

        return new Processor()->processConfiguration($configuration, [$config]);
    }

    private function extension(): ExtensionInterface
    {
        $extension = new CollaborateBundle()->getContainerExtension();
        self::assertNotNull($extension);

        return $extension;
    }
}
