<?php

declare(strict_types=1);

namespace Janalis\Collaborate\DependencyInjection\Section;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

/**
 * The `notifications.topics` branch: what a user subscribes to.
 *
 * @internal
 */
final class TopicsSection
{
    public static function node(): ArrayNodeDefinition
    {
        $node = NamedMap::node('topics', 'What a user subscribes to, name => its label and default.');
        $node
            ->arrayPrototype()
            ->children()
            ->scalarNode('label')
            ->isRequired()
            ->cannotBeEmpty()
            ->end()
            ->scalarNode('description')
            ->defaultNull()
            ->end()
            ->booleanNode('default')
            ->info('Whether a user who never chose is subscribed.')
            ->defaultTrue()
            ->end()
            ->booleanNode('mandatory')
            ->info('Whether a user may not unsubscribe.')
            ->defaultFalse()
            ->end()
            ->scalarNode('domain')
            ->info('Translation domain of the label and description.')
            ->defaultValue('messages')
            ->end()
            ->end()
            ->end();

        return $node;
    }
}
