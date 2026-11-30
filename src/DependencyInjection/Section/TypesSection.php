<?php

declare(strict_types=1);

namespace Janalis\Collaborate\DependencyInjection\Section;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

/**
 * The `notifications.types` branch: what a notification says.
 *
 * @internal
 */
final class TypesSection
{
    public static function node(): ArrayNodeDefinition
    {
        $node = NamedMap::node('types', 'What a notification says, name => its topic, sentence, label and icon.');
        $node
            ->arrayPrototype()
            ->children()
            ->scalarNode('topic')
            ->isRequired()
            ->cannotBeEmpty()
            ->end()
            ->scalarNode('sentence')
            ->info('Translation key whose placeholders the parameters of a notification fill (a % is written %%).')
            ->isRequired()
            ->cannotBeEmpty()
            ->end()
            ->scalarNode('label')
            ->info('Name the page of the notifications filters the type by.')
            ->defaultNull()
            ->end()
            ->scalarNode('icon')
            ->info('Classes of the icon a notification is shown with, or null.')
            ->defaultNull()
            ->end()
            ->scalarNode('domain')
            ->info('Translation domain of the sentence and label.')
            ->defaultValue('messages')
            ->end()
            ->end()
            ->end();

        return $node;
    }
}
