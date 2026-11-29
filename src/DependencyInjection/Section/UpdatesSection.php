<?php

declare(strict_types=1);

namespace Janalis\Collaborate\DependencyInjection\Section;

use Janalis\Collaborate\Doctrine\ChangeCollector;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

/**
 * The `updates` branch: saved-list and saved-detail refresh.
 *
 * @internal
 */
final class UpdatesSection
{
    public static function node(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('updates');
        $node
            ->info('Saved-list and saved-detail refresh; follows drafts.enabled unless set.')
            ->addDefaultsIfNotSet()
            ->children()
            ->booleanNode('enabled')
            ->defaultNull()
            ->end()
            ->scalarNode('path_pattern')
            ->info('Regex of the request paths whose writes announce updates.')
            ->defaultValue(ChangeCollector::DEFAULTS['path_pattern'])
            ->end()
            ->arrayNode('routes')
            ->info('Other routes whose writes announce updates (e.g. a sort endpoint outside the admin path).')
            ->scalarPrototype()
            ->end()
            ->defaultValue(ChangeCollector::DEFAULTS['routes'])
            ->end()
            ->integerNode('association_depth')
            ->defaultValue(ChangeCollector::DEFAULTS['association_depth'])
            ->min(0)
            ->end()
            ->arrayNode('ignored_fields')
            ->info('Changed fields that alone never announce an update.')
            ->scalarPrototype()
            ->end()
            ->defaultValue(ChangeCollector::DEFAULTS['ignored_fields'])
            ->end()
            ->integerNode('chunk')
            ->info('Records named per draft notice.')
            ->defaultValue(100)
            ->min(1)
            ->end()
            ->end();

        return $node;
    }
}
