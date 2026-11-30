<?php

declare(strict_types=1);

namespace Janalis\Collaborate\DependencyInjection\Section;

use Janalis\Collaborate\Notification\Push\PushEndpoints;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

/**
 * The `notifications.web_push` branch: a system notification when no page of the application is open.
 *
 * @internal
 */
final class WebPushSection
{
    public static function node(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('web_push');
        $node
            ->info('Web push: a system notification when no page of the application is open.')
            ->canBeEnabled()
            ->validate()
            ->ifTrue(
                static fn(array $push): bool => (
                    true === $push['enabled']
                    && (
                        !\is_string($push['public_key'] ?? null)
                        || '' === $push['public_key']
                        || !\is_string($push['private_key'] ?? null)
                        || '' === $push['private_key']
                        || !\is_string($push['subject'] ?? null)
                        || '' === $push['subject']
                    )
                ),
            )
            ->thenInvalid('Web push needs a VAPID public key, private key and subject (collaborate:push:setup): %s')
            ->end()
            ->children()
            ->scalarNode('public_key')
            ->info('VAPID public key, base64url.')
            ->defaultNull()
            ->end()
            ->scalarNode('private_key')
            ->info('VAPID private key, base64url.')
            ->defaultNull()
            ->end()
            ->scalarNode('subject')
            ->info('VAPID subject: a mailto: or https: URL push services may contact.')
            ->defaultNull()
            ->end()
            ->integerNode('ttl')
            ->info('Seconds a push service keeps a push for an offline browser.')
            ->defaultValue(86_400)
            ->min(0)
            ->end()
            ->enumNode('urgency')
            ->values(['very-low', 'low', 'normal', 'high'])
            ->defaultValue('normal')
            ->end()
            ->scalarNode('icon')
            ->info('URL of the icon of the system notification, or null.')
            ->defaultNull()
            ->end()
            ->scalarNode('title')
            ->info('Title of the system notification, a key of the collaborate domain.')
            ->defaultValue('New notification')
            ->end()
            ->enumNode('payload')
            ->info(
                'full: the sentence, translated in the language of its reader, encrypted to the browser; none: an empty push, a generic sentence.',
            )
            ->values(['full', 'none'])
            ->defaultValue('full')
            ->end()
            ->booleanNode('skip_online')
            ->info(
                'Push nothing to a user whose page holds the stream of their notifications (the subscriptions API of the hub), even a page that has not the focus; off, the service worker decides, in the page only while one has the focus.',
            )
            ->defaultFalse()
            ->end()
            ->arrayNode('endpoint_hosts')
            ->info(
                'Hosts (and their subdomains) a browser\'s push endpoint may be on: the server posts to every endpoint its users saved.',
            )
            ->scalarPrototype()
            ->cannotBeEmpty()
            ->end()
            ->defaultValue(PushEndpoints::HOSTS)
            ->requiresAtLeastOneElement()
            ->end()
            ->scalarNode('service_worker')
            ->info(
                'URL of the host\'s own service worker, which importScripts() the bundle\'s; null for the bundle\'s.',
            )
            ->defaultNull()
            ->end()
            ->end();

        return $node;
    }
}
