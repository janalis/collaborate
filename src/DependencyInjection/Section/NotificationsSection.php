<?php

declare(strict_types=1);

namespace Janalis\Collaborate\DependencyInjection\Section;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

/**
 * The `notifications` branch: the bell, its topics and types, Messenger and web push.
 *
 * @internal
 */
final class NotificationsSection
{
    public static function node(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('notifications');
        $node
            ->info(
                'Notifications: the bell of every page, the page of them all, the topics a user subscribes to, web push.',
            )
            ->canBeEnabled()
            ->validate()
            // Unlike the other flags, this one is no runtime parameter alone: it loads services, routes and the
            // Doctrine mapping of the notifications, and an env placeholder would be read as off.
            ->ifTrue(static fn(array $branch): bool => !\is_bool($branch['enabled']))
            ->thenInvalid(
                'collaborate.notifications.enabled must be true or false: it is read as the container is built (it loads services and a Doctrine mapping), so an environment variable or a string is refused: %s',
            )
            ->end()
            ->validate()
            ->ifTrue(static fn(array $branch): bool => [] !== self::unknownTopics($branch))
            ->then(static function (array $branch): never {
                throw new \InvalidArgumentException(\sprintf('Every notification type names a configured topic: %s.', implode(
                    ', ',
                    self::unknownTopics($branch),
                )));
            })
            ->end()
            ->children()
            ->scalarNode('role')
            ->info('Role a user needs to be notified, see the bell and subscribe; null for collaborate.role.')
            ->defaultNull()
            ->end()
            ->append(TopicsSection::node())
            ->append(TypesSection::node())
            ->integerNode('latest')
            ->info('Notifications the bell lists.')
            ->defaultValue(20)
            ->min(1)
            ->end()
            ->integerNode('page_size')
            ->info('Notifications the page lists at a time.')
            ->defaultValue(30)
            ->min(1)
            ->end()
            ->integerNode('max_count')
            ->info('Count above which the bell shows N+.')
            ->defaultValue(99)
            ->min(1)
            ->end()
            ->scalarNode('layout')
            ->info(
                'Template the bundle\'s pages of the notifications and of the topics extend, filling its `body` block.',
            )
            ->defaultValue('base.html.twig')
            ->end()
            ->scalarNode('page_template')
            ->info(
                'Template of the page of all notifications; the host\'s own includes @JanalisCollaborate/notifications/_page.html.twig where its layout wants it.',
            )
            ->defaultValue('@JanalisCollaborate/notifications/page.html.twig')
            ->end()
            ->scalarNode('topics_template')
            ->info(
                'Template of the page of the topics; the host\'s own includes @JanalisCollaborate/notifications/_topics.html.twig.',
            )
            ->defaultValue('@JanalisCollaborate/notifications/topics.html.twig')
            ->end()
            ->scalarNode('locales')
            ->info(
                'Service id of a Janalis\\Collaborate\\Notification\\RecipientLocaleProviderInterface: the language a push is written in.',
            )
            ->defaultNull()
            ->end()
            ->scalarNode('stream_guard')
            ->info(
                'Service id of a Janalis\\Collaborate\\Notification\\StreamGuardInterface: whether the pages may hear of their notifications over the hub.',
            )
            ->defaultNull()
            ->end()
            ->scalarNode('bus')
            ->info('Messenger bus service id: notify() then dispatches a message per recipient rather than writing.')
            ->defaultNull()
            ->end()
            ->append(WebPushSection::node())
            ->end();

        return $node;
    }

    /**
     * @param array<array-key, mixed> $branch
     *
     * @return list<array-key> the types whose topic is not configured: names a `named()` map validated as words
     */
    private static function unknownTopics(array $branch): array
    {
        $topics = \is_array($branch['topics'] ?? null) ? array_keys($branch['topics']) : [];
        $types = \is_array($branch['types'] ?? null) ? $branch['types'] : [];
        // A type holds its topic once processed (`isRequired()`); one of another kind than a name is no topic.
        $unknown = array_filter(
            $types,
            static fn(mixed $type): bool => !\in_array(\is_array($type) ? $type['topic'] : null, $topics, true),
        );

        return array_keys($unknown);
    }
}
